"""Bounded synthetic QA capture. Not an operational backup service."""
import hashlib, os, re, stat, tempfile
from pathlib import Path
from backup_lab import encode, decode, KEY_RE, MAX_MEDIA, MAX_OBJECT


def require(ok, code):
    if not ok:
        raise ValueError(code)


def inventory(rows):
    result = {}
    for name, size, sha in rows:
        require(type(name) is str and KEY_RE.fullmatch(name) and name not in result, 'CATALOG_NAME')
        require(type(size) is int and 0 < size <= MAX_OBJECT, 'CATALOG_SIZE')
        require(type(sha) is str and re.fullmatch('[a-f0-9]{64}', sha), 'CATALOG_HASH')
        result[name] = {'size': size, 'sha256': sha}
        require(len(result) <= MAX_MEDIA, 'CATALOG_COUNT')
    return result


def verify_objects(expected, objects):
    require(set(expected) == set(objects), 'CATALOG_SET')
    for name, body in objects.items():
        require(type(body) is bytes and expected[name] == {'size': len(body), 'sha256': hashlib.sha256(body).hexdigest()}, 'CATALOG_CONTENT')


def read_objects(root, expected):
    fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    objects = {}
    try:
        for name, spec in expected.items():
            require(KEY_RE.fullmatch(name), 'CATALOG_NAME')
            item = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=fd)
            with os.fdopen(item, 'rb') as f:
                before = os.fstat(f.fileno())
                require(stat.S_ISREG(before.st_mode) and before.st_size == spec['size'], 'OBJECT_TYPE_SIZE')
                body = f.read(spec['size'] + 1)
                after = os.fstat(f.fileno())
                require((before.st_size, before.st_mtime_ns, before.st_ctime_ns) == (after.st_size, after.st_mtime_ns, after.st_ctime_ns), 'OBJECT_CHANGED')
                objects[name] = body
        verify_objects(expected, objects)
        return objects
    finally:
        os.close(fd)


def capture(connection, dump_snapshot, root, key, after_snapshot=lambda: None):
    # Caller supplies a NEW idle, non-autocommit connection to a disposable database.
    require(not connection.autocommit and connection.info.transaction_status == 0, 'IDLE_CONNECTION_REQUIRED')
    with connection.transaction():
        connection.execute('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')
        snapshot = connection.execute('SELECT pg_export_snapshot()').fetchone()[0]
        expected = inventory(connection.execute('SELECT storage_key,bytes,sha256 FROM events_core.media_assets ORDER BY storage_key'))
        after_snapshot()
        dump = dump_snapshot(snapshot)
        objects = read_objects(root, expected)
        blob = encode(dump, objects, {'scope': 'synthetic-ci-only', 'consistency': 'exported-snapshot-v1', 'catalog': expected}, key)
        validate(blob, key, expected)
        return blob


def validate(blob, key, restored_catalog):
    manifest, dump, objects = decode(blob, key)
    metadata = manifest['metadata']
    require(metadata.get('consistency') == 'exported-snapshot-v1' and metadata.get('catalog') == restored_catalog, 'RESTORE_CATALOG')
    verify_objects(restored_catalog, objects)
    return dump, objects


def publish(blob, key, expected, final, before_publish=lambda: None):
    # Same-directory private temp + fsync + exclusive hard link; no overwrite.
    validate(blob, key, expected)
    final = Path(final)
    require(final.is_absolute() and final.name.endswith('.backup'), 'DESTINATION')
    fd, temporary = tempfile.mkstemp(prefix='.partial-', dir=final.parent)
    try:
        with os.fdopen(fd, 'wb') as f:
            f.write(blob)
            f.flush()
            os.fsync(f.fileno())
        before_publish()
        os.link(temporary, final)
        directory = os.open(final.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        os.unlink(temporary)
