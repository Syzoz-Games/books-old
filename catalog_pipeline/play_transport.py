"""Per-runner Play request pacing and shared backoff, without changing job slots."""
from contextlib import contextmanager
from email.utils import parsedate_to_datetime
import json
import threading
import time
from urllib.error import HTTPError

class PlayGate:
    def __init__(self, concurrency=8, interval=.125, clock=time.monotonic, sleep=time.sleep):
        self.slots=threading.BoundedSemaphore(concurrency)
        self.lock=threading.Lock()
        self.clock,self.sleep=clock,sleep
        self.interval=interval
        self.next_start=self.blocked_until=0

    def wait(self, deadline):
        while True:
            with self.lock:
                now=self.clock()
                ready=max(self.next_start,self.blocked_until)
                if now>=ready:
                    if now>=deadline:raise TimeoutError('Play request budget exhausted')
                    self.next_start=now+self.interval
                    return
                delay=ready-now
                if ready>=deadline:raise TimeoutError('Play cooldown exceeds request budget')
            self.sleep(delay)

    def throttle(self, error):
        delay=30 if error.code==429 else 5
        raw=error.headers.get('Retry-After') if error.headers else None
        if raw:
            try:delay=max(delay,float(raw))
            except ValueError:
                try:delay=max(delay,parsedate_to_datetime(raw).timestamp()-time.time())
                except (ValueError,TypeError,OverflowError):pass
        with self.lock:self.blocked_until=max(self.blocked_until,self.clock()+delay)
        print(json.dumps({'phase':'play_shared_cooldown','http_status':error.code,'seconds':round(delay,2)}),flush=True)

    @contextmanager
    def open(self, opener, request, timeout):
        deadline=self.clock()+timeout
        if not self.slots.acquire(timeout=max(0,timeout)):
            raise TimeoutError('Play request waiting for runner capacity')
        try:
            for attempt in range(3):
                self.wait(deadline)
                try:
                    response=opener(request,timeout=max(.01,deadline-self.clock()))
                    break
                except HTTPError as error:
                    if error.code!=429 and error.code<500:raise
                    self.throttle(error)
                    if attempt==2 or self.blocked_until>=deadline:raise
                    error.close()
            with response:
                yield response
        finally:self.slots.release()

GATE=PlayGate()

def open_play(request, timeout=30, *, opener):
    return GATE.open(opener,request,timeout)
