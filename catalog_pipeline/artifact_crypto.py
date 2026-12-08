"""Authenticated, bounded-memory envelopes for public-repository transport."""
import os
from pathlib import Path
import struct
import tempfile

from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.ciphers.aead import AESGCM
from cryptography.hazmat.primitives.kdf.hkdf import HKDF

MAGIC = b'SYZOZ-ARTIFACT-1\0'
CHUNK = 4 * 1024 * 1024
MAX_SIZE = 2 * 1024 * 1024 * 1024


def cipher(secret, salt):
    if not isinstance(secret, str) or len(secret) < 32:
        raise ValueError('Missing artifact encryption credential')
    key = HKDF(algorithm=hashes.SHA256(), length=32, salt=salt,
               info=b'syzoz-catalog-artifacts-v1').derive(secret.encode())
    return AESGCM(key)


def transform(source, destination, secret, context, *, decrypt=False):
    """Bind every frame to cycle/provider/slot and reject incomplete streams.

    Nothing replaces destination until all tags and the terminal frame verify.
    A random per-file salt derives a new key; frame counters never repeat.
    """
    destination = Path(destination)
    fd, temporary = tempfile.mkstemp(dir=destination.parent, prefix='.artifact-')
    try:
        with os.fdopen(fd, 'wb') as output, Path(source).open('rb') as input_file:
            if decrypt:
                header = input_file.read(len(MAGIC)+16)
                if len(header) != len(MAGIC)+16 or not header.startswith(MAGIC):
                    raise ValueError('Invalid encrypted artifact header')
            else:
                header = MAGIC+os.urandom(16)
                output.write(header)
            aes = cipher(secret, header[-16:])
            aad = header+context.encode()
            total = 0
            for sequence in range(MAX_SIZE//CHUNK+2):
                nonce = sequence.to_bytes(12, 'big')
                if decrypt:
                    length = input_file.read(4)
                    if len(length) != 4:
                        raise ValueError('Truncated artifact')
                    size = struct.unpack('>I', length)[0]
                    if not 16 <= size <= CHUNK+16:
                        raise ValueError('Invalid artifact frame size')
                    encrypted = input_file.read(size)
                    if len(encrypted) != size:
                        raise ValueError('Truncated artifact frame')
                    plain = aes.decrypt(nonce, encrypted, aad+length)
                    if not plain:
                        if input_file.read(1):
                            raise ValueError('Trailing artifact bytes')
                        break
                    output.write(plain)
                    total += len(plain)
                else:
                    plain = input_file.read(CHUNK)
                    length = struct.pack('>I', len(plain)+16)
                    output.write(length)
                    output.write(aes.encrypt(nonce, plain, aad+length))
                    total += len(plain)
                    if not plain:
                        break
                if total > MAX_SIZE:
                    raise ValueError('Artifact exceeds size limit')
            else:
                raise ValueError('Missing artifact end frame')
            output.flush()
            os.fsync(output.fileno())
        os.replace(temporary, destination)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)
