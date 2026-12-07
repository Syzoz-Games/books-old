import time
import unittest
from catalog_pipeline.steam_enrichment import PublicBuilds


def blocking_library(connection):
    connection.recv()
    time.sleep(60)  # ordinary blocking call: cooperative gevent timeout cannot help


def responding_library(connection):
    try:
        while True:
            ids, timeout = connection.recv()
            connection.send(({ids[0]:{'version':'42'}}, None))
    except EOFError:
        pass


class HardDeadlineTest(unittest.TestCase):
    def test_blocking_library_is_killed_and_values_preserved(self):
        source=PublicBuilds(target=blocking_library)
        try:
            started=time.monotonic()
            self.assertEqual(source.fetch([10], timeout=.3),({},'temporarily_unavailable'))
            self.assertLess(time.monotonic()-started,2)
            self.assertIsNone(source.process)
            self.assertEqual(source.fetch([20],timeout=.3),({},'temporarily_unavailable'))
            self.assertIsNone(source.process)
        finally:source.close()

    def test_success_reuses_session(self):
        source=PublicBuilds(target=responding_library)
        try:
            self.assertEqual(source.fetch([10],timeout=3),({10:{'version':'42'}},None))
            pid=source.process.pid
            self.assertEqual(source.fetch([20],timeout=3),({20:{'version':'42'}},None))
            self.assertEqual(source.process.pid,pid)
        finally:source.close()

if __name__=='__main__':unittest.main()
