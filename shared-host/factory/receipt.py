#!/usr/bin/env python3
"""Exact-byte QA receipt. Never confers production/install authorization."""
import argparse
import hashlib
import json
from pathlib import Path
import re
import stat
import zipfile

ENGINES = ('mysql-8.0', 'mariadb-10.6')
CHECKS = ('first_use', 'signed_update', 'migration', 'independent_recovery', 'payment_upgrade', 'payment_recovery', 'delivery_upgrade', 'delivery_recovery')
HEX = re.compile(r'[0-9a-f]{64}\Z')
COMMIT = re.compile(r'[0-9a-f]{40}\Z')


def require(ok, message):
    if not ok:
        raise ValueError(message)


def digest(path):
    with Path(path).open('rb') as f:
        return hashlib.file_digest(f, 'sha256').hexdigest()


def unique_pairs(pairs):
    result = {}
    for key, value in pairs:
        require(key not in result, 'duplicate JSON key')
        result[key] = value
    return result


def load(raw):
    return json.loads(raw, object_pairs_hook=unique_pairs)


def inspect_clean(path, commit):
    require(isinstance(commit, str) and COMMIT.fullmatch(commit), 'source commit')
    with zipfile.ZipFile(path) as z:
        infos = z.infolist()
        names = [i.filename for i in infos]
        require(len(names) == len(set(names)) and len(names) <= 200, 'ZIP member set')
        require('MANIFEST.json' in names and z.getinfo('MANIFEST.json').file_size <= 65536, 'manifest')
        manifest = load(z.read('MANIFEST.json'))
        require(manifest.get('status') == 'PRIVATE_FIRST_USE_QA_NOT_PRODUCTION' and
                manifest.get('source_commit') == commit and
                manifest.get('factory_profile') == 'disposable-ci-v1', 'QA source binding')
        files = manifest['files']; directories = manifest['directories']
        expected_dirs=['private/releases','private/control-releases'] if manifest.get('control_profile')=='versioned-v2' else ['private/releases']
        require(isinstance(files, dict) and directories == expected_dirs, 'catalog')
        require(set(names) == set(files) | {'MANIFEST.json'} | {n+'/' for n in directories}, 'ZIP manifest mismatch')
        require({'web/install.php', 'private/core/schema.sql', 'private/control/Slots.php',
                 'private/release-trust.pub', 'private/rescue/BusinessSnapshot.php'} <= set(files), 'missing components')
        for i in infos:
            name = i.filename
            mode = (i.external_attr >> 16) & 0xffff
            require(not (i.flag_bits & 1) and not stat.S_ISLNK(mode), 'unsafe ZIP member')
            if name in {'MANIFEST.json'} | {n+'/' for n in directories}:
                continue
            require(re.fullmatch(r'(?:web|private)/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.-]+', name)
                    and not any(p in ('.', '..') for p in name.split('/')), 'unsafe ZIP path')
            require(not any(p in ('_qa.php', 'config.json', 'install-token.txt', 'update-recovery-key.txt',
                                  'qa-signing.key', 'backup-vault.json') for p in name.split('/')), 'forbidden payload')
            row = files[name]
            require(set(row) == {'bytes', 'sha256'} and type(row['bytes']) is int and
                    0 <= row['bytes'] <= 16 * 1024 * 1024 and i.file_size == row['bytes'] and
                    isinstance(row['sha256'], str) and HEX.fullmatch(row['sha256']), 'member metadata')
            require(hashlib.sha256(z.read(i)).hexdigest() == row['sha256'], 'member hash')
        return {'sha256': digest(path), 'bytes': Path(path).stat().st_size,
                'schema_sha256': files['private/core/schema.sql']['sha256'], 'files': len(files)}


def freeze_update(source, output):
    """Normalize only the disposable signed QA container before it is tested.

    Never alter the signed manifest, signature or payload. This is not a
    production package builder or a substitute for Slots signature checks.
    """
    with zipfile.ZipFile(source) as src:
        names = src.namelist()
        require(len(names) == len(set(names)) and len(names) <= 200, 'update ZIP member set')
        require({'manifest.json', 'manifest.sig'} <= set(names), 'update manifest')
        require(src.getinfo('manifest.json').file_size <= 65536, 'update manifest size')
        manifest = load(src.read('manifest.json'))
        require(manifest.get('product') == 'sokna-events' and
                manifest.get('release') in ('qa-core-two', 'qa-migration-three', 'qa-payment-four', 'qa-delivery-five'), 'disposable update only')
        expected = {'manifest.json', 'manifest.sig'} | {'core/' + n for n in manifest['files']}
        for kind, catalog in manifest.get('components', {}).items():
            require(kind in ('ui', 'engine'), 'update component')
            expected |= {kind + '/' + n for n in catalog}
        require(set(names) == expected, 'update ZIP catalog')
        with zipfile.ZipFile(output, 'x', compression=zipfile.ZIP_STORED) as dst:
            for name in sorted(names):
                require(re.fullmatch(r'(?:manifest\.(?:json|sig)|(?:core|ui|engine)/[A-Za-z0-9_.-]+)', name)
                        and name.split('/')[-1] not in ('.', '..'), 'update path')
                original = src.getinfo(name)
                require(original.file_size <= 16 * 1024 * 1024 and not (original.flag_bits & 1)
                        and not stat.S_ISLNK(original.external_attr >> 16), 'update member')
                item = zipfile.ZipInfo(name, (1980, 1, 1, 0, 0, 0))
                item.create_system = 3
                item.external_attr = 0o100600 << 16
                dst.writestr(item, src.read(original), compress_type=zipfile.ZIP_STORED)
    with zipfile.ZipFile(source) as src, zipfile.ZipFile(output) as dst:
        require(set(src.namelist()) == set(dst.namelist()) and
                all(src.read(n) == dst.read(n) for n in src.namelist()), 'update readback')
    return {'sha256': digest(output)}


def aggregate(receipts, commit, run, attempt):
    require(COMMIT.fullmatch(commit) and str(run).isdigit() and str(attempt).isdigit(), 'factory identity')
    by_engine = {}
    for r in receipts:
        require(r.get('format') == 1 and r.get('source_commit') == commit and
                r.get('run_id') == run and r.get('run_attempt') == attempt and
                r.get('production_authorized') is False, 'receipt identity')
        engine = r.get('engine')
        require(engine in ENGINES and engine not in by_engine, 'engine receipt')
        require(r.get('checks') == dict.fromkeys(CHECKS, 'PASS'), 'incomplete acceptance')
        packages = r.get('packages', {})
        require(set(packages) == {'clean', 'code_update', 'migration', 'payment_clean', 'payment_migration', 'delivery_clean', 'delivery_migration'}, 'package set')
        for package in packages.values():
            require(isinstance(package, str) and HEX.fullmatch(package), 'package SHA')
        by_engine[engine] = packages
    require(set(by_engine) == set(ENGINES), 'missing engine')
    for kind in ('clean', 'code_update', 'payment_clean', 'delivery_clean'):
        require(len({p[kind] for p in by_engine.values()}) == 1, 'cross-engine ZIP mismatch: ' + kind)
    return {'format': 1, 'source_commit': commit, 'run_id': run, 'run_attempt': attempt,
            'classification': 'QA_EXACT_ZIP_ACCEPTED_NOT_PRODUCTION', 'packages': by_engine,
            'production_authorized': False}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='command', required=True)
    p = sub.add_parser('inspect'); p.add_argument('zip', type=Path); p.add_argument('commit')
    p = sub.add_parser('freeze-update'); p.add_argument('source', type=Path); p.add_argument('output', type=Path)
    p = sub.add_parser('aggregate'); p.add_argument('commit'); p.add_argument('run'); p.add_argument('attempt'); p.add_argument('receipts', nargs='+', type=Path)
    args = parser.parse_args()
    if args.command == 'inspect':
        result = inspect_clean(args.zip, args.commit)
    elif args.command == 'freeze-update':
        result = freeze_update(args.source, args.output)
    else:
        result = aggregate([load(p.read_text()) for p in args.receipts], args.commit, args.run, args.attempt)
    print(json.dumps(result, sort_keys=True))


if __name__ == '__main__':
    main()
