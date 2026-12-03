import json, pathlib, subprocess, sys
root=pathlib.Path(__file__).resolve().parent
group=sys.argv[1]
src=root/group
manifest=json.loads((root/'source-git-sha.json').read_text())[group]
expected=json.loads((root/'expected-checks.json').read_text())
if sys.argv[2]=='source':
    for path,sha in manifest:
        assert subprocess.check_output(['git','hash-object',str(src/path)],text=True).strip()==sha,path
    assert {str(x.relative_to(src)) for x in src.rglob('*') if x.is_file()}=={x[0] for x in manifest}
    print('Exact source files verified:',len(manifest))
else:
    files={'http-pdo':['http-pdo-fixture-results.json','http-pdo-results.json'],'staff':['pdo-results.json','staff-pdo-results.json'],'registration':['pdo-results.json','registration-pdo-results.json'],'ticket':['pdo-results.json','registration-pdo-results.json','ticket-pdo-results.json']}[group]
    for f in files:
        d=json.loads((src/'qa'/f).read_text())
        assert d['all_pass'] is True and [x['name'] for x in d['checks']]==expected[f] and all(x['passed'] is True for x in d['checks']),f
        print(f, len(d['checks']), 'PASS')
