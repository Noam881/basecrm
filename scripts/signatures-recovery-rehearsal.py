#!/usr/bin/env python3
"""Capture the dedicated synthetic browser fixture; restore only a fresh invocation-owned scratch DB.

No production targets are accepted. Private dumps/keys remain in /private/tmp, never in Git.
Browser tests may call `capture` synchronously immediately after completion and before strict cleanup.
"""
import hashlib
import json
import os
import pathlib
import re
import secrets
import shutil
import subprocess
import sys
import tempfile

ROOT = pathlib.Path(__file__).resolve().parents[1]
BIN = pathlib.Path('/opt/homebrew/opt/libpq@18/bin')
SOURCE = 'base_signatures_acceptance'


def readenv(path):
    result = {}
    for line in pathlib.Path(path).read_text().splitlines():
        if '=' in line and not line.startswith('#'):
            key, value = line.split('=', 1)
            result[key] = value.strip().strip('"').strip("'")
    return result


def sha(path):
    with pathlib.Path(path).open('rb') as file:
        digest = hashlib.file_digest(file, 'sha256') if hasattr(hashlib, 'file_digest') else hashlib.sha256(file.read())
    return digest.hexdigest()


def guard(env):
    if (env.get('DB_HOST'), env.get('DB_PORT'), env.get('DB_DATABASE'), env.get('DB_USERNAME')) != ('127.0.0.1', '55438', SOURCE, SOURCE):
        raise RuntimeError('Only the dedicated local synthetic acceptance source is supported.')
    if not env.get('APP_KEY') or env.get('CRM_INSTALLATION') != 'signatures-acceptance':
        raise RuntimeError('A dedicated synthetic installation and application key are required.')


def process(args, env, input=None):
    result = subprocess.run(args, cwd=ROOT, env=env, input=input, text=True, capture_output=True, timeout=60)
    if result.returncode:
        # Native/database errors may contain private values. Do not copy their output to logs/chat.
        stage = re.search(r'SYNTHETIC_RECOVERY_[A-Z_]+', result.stderr)
        raise RuntimeError('A local recovery subprocess failed: ' + (stage.group() if stage else pathlib.Path(args[0]).name))
    return result.stdout.strip()


def sql(command):
    # Existing local container, trusted Unix-socket bootstrap session. Do not inspect credentials/env.
    return process(['docker', 'exec', '-i', 'awove-base-crm-postgres-1', 'psql', '-U', 'bootstrap', '-d', 'postgres', '-At', '-v', 'ON_ERROR_STOP=1'],
                   os.environ.copy(), command)


def check(env, mode='snapshot'):
    runtime = {**os.environ, **env, 'MAIL_MAILER': 'array', 'QUEUE_CONNECTION': 'null', 'APP_ENV': 'local', 'DB_URL': ''}
    if env.get('DB_DATABASE') == SOURCE:
        # Match the HTTP app's storage bootstrap, then ask its provider for the effective private disk.
        runtime.pop('LARAVEL_STORAGE_PATH', None)
    output = process(['php', 'scripts/signatures-recovery-check.php', mode], runtime)
    try:
        return json.loads(output)
    except ValueError:
        raise RuntimeError('Recovery inspection did not return JSON in mode ' + mode + '.') from None


def safe_copytree(source, destination):
    source = pathlib.Path(source)
    if source.is_symlink() or any(p.is_symlink() for p in source.rglob('*')):
        raise RuntimeError('Recovery fixtures cannot contain symlinks.')
    shutil.copytree(source, destination)


def capture():
    envpath = ROOT/'.env.signatures-acceptance'
    env = readenv(envpath)
    guard(env)
    private = pathlib.Path('/private/tmp/basecrm-signatures-acceptance-path').read_text().strip()
    private = pathlib.Path(private)
    if not private.is_dir() or private.is_symlink() or not str(private).startswith('/private/tmp/basecrm-signatures-acceptance-'):
        raise RuntimeError('The dedicated synthetic private root is unavailable.')
    keypath = pathlib.Path(env['SIGNATURES_SEAL_KEY_PATH'])
    if keypath != private/'seal.json' or pathlib.Path(env['CRM_MANIFEST']) != private/'manifest.json':
        raise RuntimeError('The dedicated key/manifest paths do not match the synthetic fixture.')
    diskroot = pathlib.Path(check(env, 'disk-info')['private_disk_root'])
    allowed = [ROOT/'storage/installations/signatures-acceptance/private', private/'storage/installations/signatures-acceptance/private']
    if diskroot not in allowed or diskroot.is_symlink():
        raise RuntimeError('The effective private disk is outside the dedicated synthetic installation.')
    before = check(env)
    snapshot = pathlib.Path(tempfile.mkdtemp(prefix='basecrm-signatures-recovery-', dir='/private/tmp'))
    snapshot.chmod(0o700)
    try:
        dump = snapshot/'database.dump'
        process([str(BIN/'pg_dump'), '-h', '127.0.0.1', '-p', '55438', '-U', SOURCE, '-d', SOURCE, '-Fc', '--file', str(dump)],
                {**os.environ, 'PGPASSWORD': env['DB_PASSWORD']})
        dump.chmod(0o600)
        safe_copytree(diskroot/'signatures', snapshot/'ciphertext')
        keys = snapshot/'separate-key-backup'
        keys.mkdir(mode=0o700)
        for src, name in [(envpath, 'environment.env'), (keypath, 'seal.json'), (private/'manifest.json', 'manifest.json')]:
            if pathlib.Path(src).is_symlink():
                raise RuntimeError('Fixture key backup cannot follow symlinks.')
            shutil.copyfile(src, keys/name)
            (keys/name).chmod(0o600)
        after = check(env)
        if before != after:
            raise RuntimeError('The synthetic source changed during capture; retry after it is quiescent.')
        inventory = {str(p.relative_to(snapshot/'ciphertext')): sha(p) for p in (snapshot/'ciphertext').rglob('*') if p.is_file()}
        metadata = {'schema': 'base-signatures-recovery-fixture-1', 'source': SOURCE, 'before': before,
                    'storage_layout': 'effective-installation-local-disk',
                    'database_sha256': sha(dump), 'ciphertext_files': inventory, 'synthetic_only': True}
        (snapshot/'snapshot.json').write_text(json.dumps(metadata, indent=2)+'\n')
        (snapshot/'snapshot.json').chmod(0o600)
        print(json.dumps({'captured': True, 'snapshot': str(snapshot), 'artifacts': before['artifacts'], 'completed_requests': before['completed_requests']}))
    except Exception:
        shutil.rmtree(snapshot)
        raise


def restore(path):
    snapshot = pathlib.Path(path)
    if snapshot.is_symlink() or not str(snapshot).startswith('/private/tmp/basecrm-signatures-recovery-'):
        raise RuntimeError('Choose this helper’s own private synthetic snapshot.')
    metadata = json.loads((snapshot/'snapshot.json').read_text())
    if metadata.get('schema') != 'base-signatures-recovery-fixture-1' or metadata.get('source') != SOURCE or metadata.get('synthetic_only') is not True:
        raise RuntimeError('Not a synthetic recovery fixture.')
    if sha(snapshot/'database.dump') != metadata['database_sha256']:
        raise RuntimeError('The private database backup changed.')
    for relative, digest in metadata['ciphertext_files'].items():
        candidate = snapshot/'ciphertext'/relative
        if '..' in pathlib.Path(relative).parts or pathlib.Path(relative).is_absolute() or candidate.is_symlink() or sha(candidate) != digest:
            raise RuntimeError('A private ciphertext backup changed or has an unsafe path.')
    env = readenv(snapshot/'separate-key-backup/environment.env')
    guard(env)
    database = 'base_signatures_rehearsal_'+secrets.token_hex(6)
    created = False
    destination = pathlib.Path(tempfile.mkdtemp(prefix='basecrm-signatures-restored-', dir='/private/tmp'))
    destination.chmod(0o700)
    try:
        sql('CREATE DATABASE '+database+' OWNER '+SOURCE+';')
        created = True
        sql('REVOKE ALL ON DATABASE '+database+' FROM PUBLIC;')
        process([str(BIN/'pg_restore'), '-h', '127.0.0.1', '-p', '55438', '-U', SOURCE, '-d', database, '--no-owner', '--no-acl', '--exit-on-error', str(snapshot/'database.dump')],
                {**os.environ, 'PGPASSWORD': env['DB_PASSWORD']})
        storage = destination/'storage'
        for sub in ['app/private', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs']:
            (storage/sub).mkdir(parents=True, mode=0o700, exist_ok=True)
        restored_disk = destination/'private-disk'
        restored_disk.mkdir(mode=0o700)
        safe_copytree(snapshot/'ciphertext', restored_disk/'signatures')
        restored_files = {str(p.relative_to(restored_disk/'signatures')): sha(p) for p in (restored_disk/'signatures').rglob('*') if p.is_file()}
        if restored_files != metadata['ciphertext_files']:
            raise RuntimeError('The restored ciphertext inventory differs from the private file backup.')
        for name in ['seal.json', 'manifest.json']:
            shutil.copyfile(snapshot/'separate-key-backup'/name, destination/name)
            (destination/name).chmod(0o600)
        recovered = {**env, 'DB_DATABASE': database, 'LARAVEL_STORAGE_PATH': str(storage), 'SIGNATURES_RECOVERY_DISK_ROOT': str(restored_disk), 'SIGNATURES_SEAL_KEY_PATH': str(destination/'seal.json'), 'CRM_MANIFEST': str(destination/'manifest.json')}
        after = check(recovered)
        if after != metadata['before']:
            raise RuntimeError('Restored database metadata, plaintext artifact bytes or individual proofs differ from the captured source.')
        # A copied ciphertext file without the correct application key must fail closed.
        wrong = {**recovered, 'APP_KEY': 'base64:'+__import__('base64').b64encode(secrets.token_bytes(32)).decode()}
        try:
            check(wrong)
            raise RuntimeError('Wrong-key restore was accepted.')
        except RuntimeError as error:
            if str(error) == 'Wrong-key restore was accepted.':
                raise
        referenced = process([str(BIN/'psql'), '-h', '127.0.0.1', '-p', '55438', '-U', SOURCE, '-d', database, '-At', '-v', 'ON_ERROR_STOP=1',
                              '-c', 'SELECT path FROM signature_artifacts ORDER BY id LIMIT 1'],
                             {**os.environ, 'PGPASSWORD': env['DB_PASSWORD']})
        if not re.fullmatch(r'signatures/artifacts/[a-f0-9-]{36}\.enc', referenced):
            raise RuntimeError('The restored artifact reference has an unsafe path.')
        missing = restored_disk/referenced
        parked = missing.with_suffix('.parked')
        missing.rename(parked)
        try:
            try:
                check(recovered)
                raise RuntimeError('Missing-file restore was accepted.')
            except RuntimeError as error:
                if str(error) == 'Missing-file restore was accepted.':
                    raise
        finally:
            parked.rename(missing)
        if check(recovered) != after:
            raise RuntimeError('A repaired file restore failed reconciliation.')
        revoked = check(recovered, 'revoke-restored')
        result = {'schema': 'base-signatures-recovery-result-1', 'synthetic_only': True, 'source_mutated_by_rehearsal': False,
                  'database_dump_restored': True, 'metadata_matches': True, 'ciphertext_inventory_matches': True,
                  'plaintext_artifacts_match': True, 'separate_signing_key_restored': True, 'individual_seals_verified': after['acceptance_proofs'],
                  'wrong_application_key_refused': True, 'missing_ciphertext_refused': True, 'restored_credentials_revoked': revoked['restored_credentials_revoked'],
                  'restored_access_service_counts': revoked['restored_access_service_counts'],
                  'restored_access_service_idempotent': revoked['restored_access_service_idempotent'],
                  'restored_access_audit_retained': True,
                  'completed_requests': after['completed_requests'], 'artifacts': after['artifacts'], 'artifact_sha256': after['artifact_sha256'],
                  'backed_up_ciphertext_files': len(metadata['ciphertext_files']),
                  'database_backup_sha256': metadata['database_sha256']}
        (snapshot/'recovery-result.json').write_text(json.dumps(result, indent=2)+'\n')
        print(json.dumps(result))
    finally:
        if created:
            sql('DROP DATABASE '+database+';')
        shutil.rmtree(destination)


if __name__ == '__main__':
    try:
        if len(sys.argv) == 2 and sys.argv[1] == 'capture':
            capture()
        elif len(sys.argv) == 3 and sys.argv[1] == 'restore':
            restore(sys.argv[2])
        else:
            raise RuntimeError('Usage: signatures-recovery-rehearsal.py capture | restore /private/tmp/basecrm-signatures-recovery-...')
    except Exception as error:
        print(json.dumps({'ok': False, 'error': str(error)}), file=sys.stderr)
        sys.exit(1)
