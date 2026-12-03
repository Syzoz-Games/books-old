import unittest
from unittest.mock import patch
from catalog_pipeline.discovery import PlayDiscovery
from play_discovery import sitemap_url

class PlayDiscoveryURLs(unittest.TestCase):
    def test_actual_published_filename(self):
        self.assertEqual(sitemap_url("2026-12-02_123456789",4,80),"https://play.google.com/sitemaps/play_sitemaps_2026-12-02_123456789-00004-of-80.xml.gz")
    def test_worker_uses_shared_builder(self):
        worker=PlayDiscovery(1,lambda payload,timeout:{"processed":0})
        with patch("catalog_pipeline.discovery.sitemap",return_value=([],{})) as fetch:
            worker.run_page({"snapshot":"2026-12-02_123456789","pages":80},4,worker.worker.clock()+120)
        fetch.assert_called_once_with(sitemap_url("2026-12-02_123456789",4,80))

if __name__=="__main__":unittest.main()
