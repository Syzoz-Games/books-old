import unittest
from catalog_pipeline.sitemap_audit import audit


class MembershipAuditTests(unittest.TestCase):
    def test_absence_requires_every_page_successfully_checked(self):
        result=audit('2026-12-02_1796241521',3,['com.example.target'],2,fetch=lambda *a,**k:(['com.example.other'],{}))
        self.assertTrue(result['all_pages_checked']);self.assertEqual(result['absent'],['com.example.target'])
        self.assertEqual(result['checked_pages'],3);self.assertEqual(result['unresolved'],[])

    def test_unreadable_file_never_proves_absence(self):
        def fetch(url,**kwargs):
            if '-00001-' in url:raise OSError('unavailable')
            return [],{}
        result=audit('2026-12-02_1796241521',3,['com.example.target'],2,fetch=fetch)
        self.assertFalse(result['all_pages_checked']);self.assertEqual(result['absent'],[])
        self.assertEqual(result['unresolved'],['com.example.target']);self.assertEqual(len(result['failures']),1)

    def test_exact_match_keeps_source_evidence_and_stops(self):
        def fetch(url,**kwargs):
            return ['com.example.target.android'] if '-00000-' in url else ['com.example.target'],{}
        result=audit('2026-12-02_1796241521',10,['com.example.target'],1,fetch=fetch)
        self.assertEqual(result['checked_pages'],2);self.assertEqual(result['found']['com.example.target']['page'],1)
        self.assertEqual(result['absent'],[]);self.assertEqual(result['unresolved'],[])

    def test_invalid_target_cannot_be_used_as_a_url(self):
        with self.assertRaises(ValueError):audit('2026-12-02_1796241521',3,['https://example.com'],1)


if __name__=='__main__':unittest.main()
