import json
import unittest
from catalog_pipeline.market_ratings import parse_market_response, enrich_market_ratings

class Markets(unittest.TestCase):
    def frame(self, score, count):
        rating=[[None,score],None,[None,count]]
        data=[None,[None,None,[{'52':rating}],{'12':[['com.example.game']]}]]
        return json.dumps([['wrb.fr','Ws7gDc',json.dumps(data),None,None,None,'com.example.game']]).encode()
    def test_scores_and_zero(self):
        for score,count,status in [(4.2,12,'ok'),(None,0,'not_rated')]:
            rows,errors=parse_market_response(self.frame(score,count),['com.example.game'],'GB',1)
            self.assertFalse(errors);self.assertEqual(rows['com.example.game']['status'],status)
    def test_unknown_not_zero(self):
        rows,errors=parse_market_response(self.frame(None,None),['com.example.game'],'GB',1)
        self.assertFalse(rows);self.assertTrue(errors)
    def test_no_extra_calls_without_membership(self):
        def fetch(*a,**kw):self.fail('Unexpected call')
        self.assertEqual(enrich_market_ratings({'x':{}},{},100,clock=lambda:0,fetch=fetch),{'x':{}})
    def test_country_batch_and_removed(self):
        calls=[]
        def fetch(packages,code,timeout):
            calls.append((packages,code));return {p:{'code':code,'rating':4.0,'status':'ok'} for p in packages},{},123
        records={'a':{},'b':{},'c':{'availability':'removed'}}
        enrich_market_ratings(records,{p:['GB'] for p in records},100,clock=lambda:0,fetch=fetch)
        self.assertEqual(calls,[(['a','b'],'GB')]);self.assertNotIn('market_ratings',records['c'])
        self.assertEqual(records['a']['market_ratings'][0]['checked_at'],123)
    def test_failure_preserved_and_deadline(self):
        calls=[]
        def fetch(*a,**kw):calls.append(1);raise OSError()
        records={'a':{}}
        enrich_market_ratings(records,{'a':['GB']},100,clock=lambda:0,fetch=fetch)
        self.assertEqual(len(calls),2);self.assertEqual(records['a']['market_ratings'][0]['status'],'unavailable')
        calls.clear();enrich_market_ratings({'a':{}},{'a':['GB']},100,clock=lambda:90,fetch=fetch);self.assertFalse(calls)
    def test_us_rejected(self):
        with self.assertRaises(ValueError):enrich_market_ratings({'a':{}},{'a':['US']},100,clock=lambda:0)

if __name__=='__main__':unittest.main()
