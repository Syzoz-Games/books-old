from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from cryptography.exceptions import InvalidTag
from catalog_pipeline.artifact_crypto import transform


class ArtifactEncryptionTests(unittest.TestCase):
    def test_frames_roundtrip_and_reject_tampering_without_replacing_output(self):
        with tempfile.TemporaryDirectory() as directory, patch('catalog_pipeline.artifact_crypto.CHUNK',64):
            root=Path(directory)
            source, encrypted, output=(root/name for name in ('in','encrypted','out'))
            secret='test-key-'*8
            source.write_bytes(b'private assignment token '*20)
            transform(source,encrypted,secret,'56/steam/12')
            original=encrypted.read_bytes()
            self.assertNotIn(b'private assignment',original)
            transform(encrypted,output,secret,'56/steam/12',decrypt=True)
            self.assertEqual(output.read_bytes(),source.read_bytes())
            for damaged in (original[:-1],original+b'extra',original[:50]+bytes([original[50]^1])+original[51:]):
                encrypted.write_bytes(damaged)
                output.write_bytes(b'previous good output')
                with self.assertRaises((ValueError,InvalidTag)):
                    transform(encrypted,output,secret,'56/steam/12',decrypt=True)
                self.assertEqual(output.read_bytes(),b'previous good output')
            encrypted.write_bytes(original)
            with self.assertRaises(InvalidTag):
                transform(encrypted,output,secret,'56/steam/13',decrypt=True)


if __name__=='__main__':unittest.main()
