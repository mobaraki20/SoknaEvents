import hashlib
import json
import tempfile
import unittest
import zipfile
from pathlib import Path
from receipt import aggregate, inspect_clean, freeze_update, CHECKS, ENGINES

COMMIT = 'a' * 40


def fixtures():
    return [{'format': 1, 'source_commit': COMMIT, 'run_id': '12', 'run_attempt': '1',
             'engine': engine, 'checks': dict.fromkeys(CHECKS, 'PASS'),
             'packages': {'clean': '1'*64, 'code_update': '2'*64, 'migration': str(i+3)*64, 'payment_clean': '5'*64, 'payment_migration': str(i+6)*64, 'delivery_clean':'8'*64, 'delivery_migration':str(i+1)*64},
             'production_authorized': False} for i, engine in enumerate(ENGINES)]


class Receipts(unittest.TestCase):
    def test_exact(self):
        result = aggregate(fixtures(), COMMIT, '12', '1')
        self.assertFalse(result['production_authorized'])
        self.assertEqual(result['classification'], 'QA_EXACT_ZIP_ACCEPTED_NOT_PRODUCTION')

    def test_mutated(self):
        for key, value in [('source_commit', 'b'*40), ('run_id', '13'), ('run_attempt', '2'),
                           ('production_authorized', True), ('checks', {'first_use': 'PASS'}),
                           ('engine', ENGINES[1]), ('packages', {'clean': '1'*64})]:
            with self.subTest(key=key):
                rows = fixtures(); rows[0][key] = value
                with self.assertRaises(ValueError):
                    aggregate(rows, COMMIT, '12', '1')

    def test_wrong_bytes(self):
        for kind in ('clean', 'code_update', 'payment_clean','delivery_clean'):
            rows = fixtures(); rows[0]['packages'][kind] = 'f'*64
            with self.assertRaises(ValueError):
                aggregate(rows, COMMIT, '12', '1')

    def test_missing_engine(self):
        with self.assertRaises(ValueError):
            aggregate(fixtures()[:1], COMMIT, '12', '1')


class CleanZip(unittest.TestCase):
    def make(self, path, *, extra=None, changed=False, forbidden=False, wrong_commit=False):
        payload = dict.fromkeys(['web/install.php', 'private/core/schema.sql', 'private/control/Slots.php',
                                 'private/release-trust.pub', 'private/rescue/BusinessSnapshot.php'], b'synthetic')
        if forbidden:
            payload['private/config.json'] = b'never'
        manifest = {'status': 'PRIVATE_FIRST_USE_QA_NOT_PRODUCTION',
                    'source_commit': 'b'*40 if wrong_commit else COMMIT,
                    'factory_profile': 'disposable-ci-v1', 'directories': ['private/releases'],
                    'files': {n: {'bytes': len(v), 'sha256': hashlib.sha256(v).hexdigest()} for n,v in payload.items()}}
        if changed:
            payload['web/install.php'] = b'tampered!'
        with zipfile.ZipFile(path, 'w') as z:
            for n,v in payload.items(): z.writestr(n,v)
            z.writestr('private/releases/', b'')
            z.writestr('MANIFEST.json', json.dumps(manifest))
            if extra: z.writestr(extra, b'bad')

    def test_manifest(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d)/'clean.zip'; self.make(p)
            self.assertEqual(inspect_clean(p, COMMIT)['files'], 5)

    def test_invalid_archive(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d)/'clean.zip'
            for kwargs in ({'extra': '../bad'}, {'extra': 'private/extra'}, {'changed': True},
                           {'forbidden': True}, {'wrong_commit': True}):
                with self.subTest(kwargs=kwargs):
                    self.make(p, **kwargs)
                    with self.assertRaises(ValueError): inspect_clean(p, COMMIT)


class FrozenUpdate(unittest.TestCase):
    def test_exact_bytes(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d)
            manifest = {'product': 'sokna-events', 'release': 'qa-core-two', 'files': {'a.php': {}}}
            rows = {'manifest.json': json.dumps(manifest).encode(), 'manifest.sig': b'signature', 'core/a.php': b'php'}
            for i, date in enumerate(((2025,1,1,0,0,0), (2026,1,1,0,0,0))):
                with zipfile.ZipFile(p/f'in{i}.zip', 'w') as z:
                    for n,v in rows.items(): z.writestr(zipfile.ZipInfo(n,date),v)
                freeze_update(p/f'in{i}.zip', p/f'out{i}.zip')
            self.assertEqual((p/'out0.zip').read_bytes(), (p/'out1.zip').read_bytes())
            with zipfile.ZipFile(p/'out0.zip') as z:
                self.assertEqual({n:z.read(n) for n in z.namelist()}, rows)
            with self.assertRaises(FileExistsError): freeze_update(p/'in0.zip', p/'out0.zip')


if __name__ == '__main__': unittest.main()
