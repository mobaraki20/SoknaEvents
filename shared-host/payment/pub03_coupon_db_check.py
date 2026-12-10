"""Targeted PUB-03 extension for the existing disposable checkout fixture.
Not a new workflow; call only inside the already-authorized installed synthetic QA.
NOT_RUN: no live DB or verified fixture available in this workspace.
"""
import os
import uuid
from datetime import datetime, timezone
from urllib.parse import urlsplit


def check_coupon_unavailable(*, base, origin, mgr, ctx, staff_csrf, buyer_csrf,
                             event, selection, expired_code, exhausted_code,
                             expiry_timezone, check):
    """The caller prepares codes by the normal authorized management path.
    Use an independent synthetic published event, a still-available selection,
    a naturally expired enabled code with unused quota, and an enabled unexpired
    code actually consumed to its limit by the ordinary booking lifecycle.
    Verify current API contract and timestamp semantics when integrating.
    Do not directly update quota/time or enable real payment/SMS.
    """
    assert os.environ.get('GITHUB_ACTIONS') == 'true'
    assert os.environ.get('SOKNA_DISPOSABLE_DB') == 'YES'
    u = urlsplit(base)
    assert u.scheme == 'https' and u.hostname in ('localhost', '127.0.0.1') and u.port
    assert origin == f'{u.scheme}://{u.netloc}'
    assert selection['event'] == event and selection['quantity'] > 0
    assert expired_code != exhausted_code

    def post(context, path, body, csrf, status=200):
        r = context.request.post(base + '/api/' + path, data=body,
                                 headers={'Origin': origin, 'X-CSRF-Token': csrf,
                                          'Content-Type': 'application/json'},
                                 max_redirects=0)
        assert r.status == status, (path, r.status, status)
        return r.json()

    def manager_event():
        events = post(mgr, 'manage/list', {}, staff_csrf)['events']
        return next(x for x in events if x['id'] == event)

    def time_utc(v):
        dt = datetime.fromisoformat(v.replace('Z', '+00:00'))
        if dt.tzinfo is None:
            assert expiry_timezone is not None
            dt = dt.replace(tzinfo=expiry_timezone)
        return dt.astimezone(timezone.utc)

    def codes_snapshot():
        data = manager_event()
        return data['version'], {c['code']: (c['used'], c['max_uses'],
                                             c['enabled'], c['expires_at'])
                                 for c in data['discount_codes']}

    def booking_snapshot():
        d = post(mgr, 'report/summary', {'event': event}, staff_csrf)
        assert d['event'] == event and d['finance'] is not None
        keys = ('capacity', 'confirmed_people', 'held_people', 'available',
                'confirmed_bookings', 'held_bookings', 'expired_bookings',
                'cancelled_bookings', 'finance', 'online_payments')
        assert all(k in d for k in keys[:-1])
        return {k: d[k] for k in keys if k in d}

    v, codes = codes_snapshot()
    used, limit, enabled, expires = codes[expired_code]
    assert enabled is True and used < limit and time_utc(expires) < datetime.now(timezone.utc)
    used, limit, enabled, expires = codes[exhausted_code]
    assert enabled is True and used == limit and limit > 0 and time_utc(expires) > datetime.now(timezone.utc)
    initial = booking_snapshot()
    # Establish that selection and event are still usable, not a capacity error.
    body = dict(selection, code=None)
    q = post(ctx, 'customer/quote', body, buyer_csrf)
    assert q['event_version'] == v and q['quantity'] == body['quantity']
    assert int(q['gross_irr']) - int(q['discount_irr']) == int(q['amount_irr'])
    for label, code in (('expired', expired_code), ('exhausted', exhausted_code)):
        rejected = post(ctx, 'customer/quote', dict(body, code=code), buyer_csrf, 409)
        assert rejected.get('error') == 'code unavailable'
        # Try the normal, version-bound hold endpoint. If a regression accepts it,
        # the assertion fails in the disposable test; no real service is contacted.
        hold = dict(body, code=code, first='آزمایش', last='تخفیف نامعتبر',
                    key=uuid.uuid4().hex, event_version=v,
                    expected_amount_irr=q['amount_irr'])
        rejected_hold = post(ctx, 'customer/hold', hold, buyer_csrf, 409)
        assert rejected_hold.get('error') == 'code unavailable'
        assert codes_snapshot() == (v, codes)
        assert booking_snapshot() == initial
        check('PUB-03 real DB ' + label + ' coupon rejected on quote and hold without usage or booking/finance mutation', True)
