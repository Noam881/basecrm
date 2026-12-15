<?php

/**
 * Standalone synthetic lock-contention test. It never migrates or writes base_test.
 * Run explicitly with: php tests/Concurrency/signatures-race.php
 * Requires local Docker PostgreSQL and pcntl; creates/drops one nonce database.
 */

use App\Models\User;
use Awove\Core\Models\Contact;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\Delivery;
use Awove\Signatures\Models\Recipient;
use Awove\Signatures\Models\SignatureRequest;
use Awove\Signatures\Models\SigningSession;
use Awove\Signatures\Models\Template;
use Awove\Signatures\Models\TemplateVersion;
use Awove\Signatures\Services\Artifacts;
use Awove\Signatures\Services\Deliveries;
use Awove\Signatures\Services\GuestAccess;
use Awove\Signatures\Services\Integrity;
use Awove\Signatures\Services\MailGateway;
use Awove\Signatures\Services\Pdf;
use Awove\Signatures\Services\Workflow;
use Awove\Signatures\SignaturesModule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';

final class RaceFailure extends RuntimeException {}

final class RacePdf extends Pdf
{
    public function preflight(): array
    {
        return ['ready' => true, 'synthetic_concurrency_only' => true, 'version' => 1];
    }

    public function ready(): bool
    {
        return true;
    }

    public function render(string $bytes, array $fields, array $values): string
    {
        return $bytes; // PDF preservation is separately tested with the real worker.
    }
}

final class RaceMail extends MailGateway
{
    public array $messages = [];

    public function configured(): bool
    {
        return true;
    }

    public function send(string $to, string $subject, string $html, string $key): array
    {
        if (! str_ends_with($to, '@example.test')) {
            throw new RuntimeException('The synthetic transport refuses non-test destinations.');
        }
        $this->messages[] = $html;

        return ['provider' => 'synthetic-memory', 'id' => 'memory-'.count($this->messages)];
    }
}

function raceCheck(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RaceFailure($message);
    }
}

function raceDocker(array $arguments, ?string $input = null): Process
{
    $process = new Process(['docker', ...$arguments], null, null, $input, 60);
    $process->run();
    raceCheck($process->isSuccessful(), 'The local isolated database operation failed.');

    return $process;
}

function raceMessage($socket): array
{
    stream_set_timeout($socket, 20);
    $line = fgets($socket);
    raceCheck(is_string($line), 'A synthetic worker failed to report in time.');
    $message = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
    raceCheck(is_array($message), 'A synthetic worker returned invalid metadata.');

    return $message;
}

function raceWrite($socket, array $message): void
{
    $bytes = json_encode($message, JSON_THROW_ON_ERROR)."\n";
    raceCheck(fwrite($socket, $bytes) === strlen($bytes), 'The local test barrier failed.');
}

function raceFixture(User $user, RaceMail $mail): array
{
    $template = Template::create(['name' => 'הסכם בדיקת מקביליות בלבד', 'language' => 'he', 'created_by' => $user->id]);
    $source = app(Artifacts::class)->put("%PDF-1.4\n% SYNTHETIC CONCURRENCY ONLY\n%%EOF", 'template', templateId: $template->id);
    $roles = [['key' => 'signer', 'label' => 'חותם בדיקה', 'order' => 1]];
    $fields = [['key' => 'signature', 'label' => 'חתימה', 'type' => 'signature', 'source' => 'recipient', 'role' => 'signer', 'required' => true, 'page' => 1, 'x' => .1, 'y' => .3, 'width' => .5, 'height' => .1, 'font_size' => 12]];
    $version = TemplateVersion::create(['template_id' => $template->id, 'version' => 1, 'artifact_id' => $source->id, 'fields' => $fields, 'roles' => $roles, 'policy' => ['method' => 'email'], 'consent_text' => 'בדיקה סינתטית בלבד', 'consent_version' => 'race-1', 'document_type' => 'demo', 'language' => 'he', 'readiness' => ['pages' => [['page' => 1, 'width' => 595, 'height' => 842, 'rotation' => 0]]], 'retention_years' => 1, 'created_by' => $user->id]);
    $template->update(['version' => 1, 'current_version_id' => $version->id]);
    $contact = Contact::create(['name' => 'Noa Cohen', 'email' => 'noa.synthetic@example.test', 'created_by' => $user->id, 'search_key' => 'noacohen']);
    $request = app(Workflow::class)->prepare($user, ['template_version_id' => $version->id, 'contact_id' => $contact->id, 'values' => [], 'expires_at' => now()->addMinutes(2)->toIso8601String(), 'recipients' => [['role' => 'signer', 'name' => 'Noa Cohen', 'email' => 'noa.synthetic@example.test', 'phone' => '+972505550101', 'capacity' => 'Synthetic individual']]]);
    app(Workflow::class)->send($user, $request->id);
    $delivery = Delivery::where('request_id', $request->id)->where('kind', 'invitation')->firstOrFail();
    app(Deliveries::class)->deliver($delivery->id);
    $html = end($mail->messages);
    raceCheck(preg_match('~href="([^\"]+)"~', $html, $link) === 1, 'The synthetic invitation was not generated.');
    $url = html_entity_decode($link[1]);
    $session = app(GuestAccess::class)->exchange(basename(parse_url($url, PHP_URL_PATH)), parse_url($url, PHP_URL_FRAGMENT))['session'];
    $challenge = app(GuestAccess::class)->challenge($session);
    app(Deliveries::class)->deliver(Delivery::where('payload->challenge_id', $challenge->id)->firstOrFail()->id);
    $html = end($mail->messages);
    raceCheck(preg_match('~<strong>([0-9]{6})</strong>~', $html, $code) === 1, 'The synthetic verification was not generated.');
    app(GuestAccess::class)->verify($session, $code[1]);
    unset($html, $link, $url, $code);

    return ['request' => $request->id, 'session' => $session->id, 'actor' => $user->id, 'expires_at' => $request->expires_at->toIso8601String()];
}

function racePerform(string $action, array $fixture): array
{
    $workflow = app(Workflow::class);
    if ($action === 'insert') {
        // Intentionally bypass Workflow only in this isolated test, to contend on the database index itself.
        $session = SigningSession::findOrFail($fixture['session']);
        $receipt = ['schema' => 'synthetic-unique-index-only', 'request_id' => $fixture['request'], 'recipient_id' => $session->recipient_id];
        $seal = app(Integrity::class)->seal($receipt);
        $a = Acceptance::create(['request_id' => $fixture['request'], 'recipient_id' => $session->recipient_id,
            'artifact_id' => SignatureRequest::findOrFail($fixture['request'])->current_artifact_id, 'session_id' => $session->id,
            'document_sha256' => $session->document_sha256, 'fields' => ['signature' => 'Noa Cohen'], 'consent_text' => 'Synthetic index test only',
            'consent_version' => 'race-index-1', 'verification_method' => 'email', 'accepted_at' => now(), 'receipt' => $receipt, 'seal' => $seal['seal'], 'key_id' => $seal['key_id']]);

        return ['ok' => true, 'acceptance' => $a->id];
    }
    if ($action === 'accept') {
        $session = SigningSession::findOrFail($fixture['session']);
        $acceptance = $workflow->accept($session, ['values' => ['signature' => 'Noa Cohen'], 'consent' => '1', 'document_sha256' => $session->document_sha256]);

        return ['ok' => true, 'acceptance' => $acceptance->id];
    }
    $workflow->stop($action === 'expire' ? null : User::findOrFail($fixture['actor']), $fixture['request'], $action === 'expire' ? 'expired' : 'cancelled', 'Synthetic concurrency test');

    return ['ok' => true];
}

function raceSpawn(string $action, array $fixture, bool $hold): array
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    raceCheck($pair !== false, 'Local test sockets are unavailable.');
    // Never share an inherited PostgreSQL backend socket across processes.
    DB::disconnect();
    $pid = pcntl_fork();
    raceCheck($pid >= 0, 'Independent PHP processes are unavailable.');
    if ($pid === 0) {
        fclose($pair[0]);
        try {
            DB::purge();
            $backend = DB::selectOne('SELECT pg_backend_pid() AS pid')->pid;
            raceWrite($pair[1], ['ready' => true, 'backend' => $backend]);
            raceCheck((raceMessage($pair[1])['command'] ?? '') === 'go', 'Invalid test barrier.');
            if (isset($fixture['clock'])) {
                CarbonImmutable::setTestNow($fixture['clock']);
                Carbon::setTestNow($fixture['clock']);
            }
            $result = $hold ? DB::transaction(function () use ($pair, $fixture, $action) {
                $inserted = null;
                if ($action === 'insert') {
                    $inserted = racePerform($action, $fixture);
                } else {
                    SignatureRequest::whereKey($fixture['request'])->lockForUpdate()->firstOrFail();
                }
                raceWrite($pair[1], ['locked' => true]);
                raceCheck((raceMessage($pair[1])['command'] ?? '') === 'release', 'Invalid test barrier.');

                return $inserted ?? racePerform($action, $fixture);
            }) : racePerform($action, $fixture);
            raceWrite($pair[1], $result);
        } catch (QueryException $error) {
            raceWrite($pair[1], ['ok' => false, 'sqlstate' => $error->getCode()]);
        } catch (HttpException $error) {
            raceWrite($pair[1], ['ok' => false, 'status' => $error->getStatusCode()]);
        } catch (Throwable $error) {
            raceWrite($pair[1], ['ok' => false, 'error_type' => get_class($error)]);
        }
        DB::disconnect();
        fclose($pair[1]);
        exit(0);
    }
    fclose($pair[1]);
    $ready = raceMessage($pair[0]);
    raceCheck(($ready['ready'] ?? false) === true, 'Worker did not become ready.');

    return ['pid' => $pid, 'backend' => $ready['backend'], 'socket' => $pair[0]];
}

function raceRun(string $name, string $first, string $second, array $fixture, string $expected, int $count): array
{
    $a = $b = null;
    try {
        $a = raceSpawn($first, $fixture, true);
        raceWrite($a['socket'], ['command' => 'go']);
        raceCheck((raceMessage($a['socket'])['locked'] ?? false) === true, 'The winning request lock was not held.');
        $b = raceSpawn($second, $fixture, false);
        raceCheck($a['backend'] !== $b['backend'], 'The test reused a PostgreSQL connection.');
        raceWrite($b['socket'], ['command' => 'go']);
        $blocked = false;
        $deadline = microtime(true) + 10;
        do {
            $waiting = DB::selectOne('SELECT wait_event_type, ? = ANY(pg_blocking_pids(pid)) AS blocked_by_winner FROM pg_stat_activity WHERE pid = ?', [$a['backend'], $b['backend']]);
            $blocked = $waiting && $waiting->wait_event_type === 'Lock' && $waiting->blocked_by_winner;
            if (! $blocked) {
                usleep(20000);
            }
        } while (! $blocked && microtime(true) < $deadline);
        raceCheck($blocked, 'No genuine independent-process row-lock contention was observed.');
        raceWrite($a['socket'], ['command' => 'release']);
        $one = raceMessage($a['socket']);
        $two = raceMessage($b['socket']);
        raceCheck(($one['ok'] ?? false) === true, 'The winning workflow action failed.');
        if ($first === 'insert') {
            raceCheck(($two['ok'] ?? true) === false && ($two['sqlstate'] ?? null) === '23505', 'The unique recipient acceptance index did not reject the concurrent insert.');
        } elseif ($first === $second) {
            raceCheck(($two['ok'] ?? false) === true && ($one['acceptance'] ?? null) === ($two['acceptance'] ?? null), 'Concurrent acceptance did not return one durable receipt.');
        } else {
            raceCheck(($two['ok'] ?? true) === false && in_array($two['status'] ?? 0, [403, 409], true), 'The losing workflow action was not safely rejected.');
        }
        raceCheck(SignatureRequest::findOrFail($fixture['request'])->status === $expected, 'The request ended in an invalid race state.');
        raceCheck(Acceptance::where('request_id', $fixture['request'])->count() === $count, 'The race wrote the wrong acceptance count.');
        raceCheck(DB::table('signature_evidence_events')->where('request_id', $fixture['request'])->where('event', 'accepted')->count() === ($first === 'insert' ? 0 : $count), 'Acceptance evidence was duplicated or lost.');
        raceCheck(Recipient::where('request_id', $fixture['request'])->firstOrFail()->status === ($first === 'insert' ? 'verified' : ($count ? 'signed' : $expected)), 'Recipient state disagrees with durable evidence.');

        return ['case' => $name, 'processes' => 2, 'row_lock_contention_observed' => $first !== 'insert', 'unique_index_contention_observed' => $first === 'insert', 'state' => $expected, 'acceptances' => $count, 'passed' => true];
    } finally {
        foreach ([$a, $b] as $worker) {
            if ($worker !== null) {
                fclose($worker['socket']);
                if (pcntl_waitpid($worker['pid'], $status, WNOHANG) === 0) {
                    posix_kill($worker['pid'], SIGTERM);
                    pcntl_waitpid($worker['pid'], $status);
                }
            }
        }
    }
}

$created = false;
$directory = null;
$database = 'base_signatures_race_'.(getenv('BASE_SIGNATURES_RACE_NONCE') ?: bin2hex(random_bytes(6)));
$container = 'awove-base-crm-postgres-1';
$summary = ['database' => $database, 'source_database_untouched' => true, 'cases' => [], 'passed' => false];
$exit = 1;
try {
    raceCheck(extension_loaded('pcntl') && extension_loaded('sodium'), 'pcntl and sodium are required.');
    $base = dirname(__DIR__, 2);
    Dotenv\Dotenv::createImmutable($base, '.env.testing')->safeLoad();
    raceCheck(($_ENV['APP_ENV'] ?? '') === 'testing' && ($_ENV['DB_CONNECTION'] ?? '') === 'pgsql' && ($_ENV['DB_DATABASE'] ?? '') === 'base_test'
        && in_array($_ENV['DB_HOST'] ?? '', ['127.0.0.1', 'localhost', '::1'], true) && ($_ENV['DB_USERNAME'] ?? '') === 'base_test', 'This harness only accepts the dedicated loopback base_test source configuration.');
    $pdo = new PDO('pgsql:host='.$_ENV['DB_HOST'].';port='.$_ENV['DB_PORT'].';dbname=base_test', $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD'] ?? '');
    raceCheck($pdo->query('SELECT current_database()')->fetchColumn() === 'base_test', 'The source connection was not the dedicated test database.');
    $pdo = null;
    $host = trim(raceDocker(['context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'])->getOutput());
    raceCheck(str_starts_with($host, 'unix://'), 'Only a local Unix-socket Docker context is accepted.');
    $ports = json_decode(raceDocker(['inspect', '--format', '{{json .NetworkSettings.Ports}}', $container])->getOutput(), true, 8, JSON_THROW_ON_ERROR);
    raceCheck(($ports['5432/tcp'][0]['HostIp'] ?? null) === '127.0.0.1' && ($ports['5432/tcp'][0]['HostPort'] ?? null) === $_ENV['DB_PORT'], 'The Docker container is not the selected local test PostgreSQL server.');
    raceCheck(preg_match('/^base_signatures_race_[a-f0-9]{12}$/D', $database) === 1, 'Invalid scratch database name.');
    raceDocker(['exec', '-i', $container, 'sh', '-c', 'exec psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres'], 'CREATE DATABASE "'.$database.'" OWNER "base_test";');
    $created = true;
    $directory = sys_get_temp_dir().'/signature-race-'.bin2hex(random_bytes(8));
    raceCheck(mkdir($directory, 0700), 'Private test storage could not be created.');
    $manifest = json_decode(file_get_contents($base.'/installations/examples/alpha/manifest.json'), true, 64, JSON_THROW_ON_ERROR);
    $manifest = [...$manifest, 'name' => 'Synthetic concurrency only', 'modules' => ['signatures'], 'capabilities' => ['sales' => true], 'locale' => 'he', 'timezone' => 'Asia/Jerusalem'];
    file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    $pair = sodium_crypto_sign_keypair();
    $public = sodium_crypto_sign_publickey($pair);
    file_put_contents($directory.'/seal.json', json_encode(['schema' => 1, 'key_id' => 'synthetic-race-key', 'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair)), 'public_key' => base64_encode($public)], JSON_THROW_ON_ERROR));
    chmod($directory.'/seal.json', 0600);
    foreach (['DB_DATABASE' => $database, 'DB_URL' => '', 'APP_DEBUG' => 'false', 'CRM_MANIFEST' => $directory.'/manifest.json', 'CACHE_STORE' => 'array', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array'] as $key => $value) {
        $_ENV[$key] = $_SERVER[$key] = $value;
        putenv($key.'='.$value);
    }
    $app = require $base.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    config(['database.connections.pgsql.url' => null, 'database.connections.pgsql.database' => $database, 'core.manifest' => $directory.'/manifest.json', 'cache.default' => 'array', 'queue.default' => 'sync', 'mail.default' => 'array',
        'filesystems.disks.race' => ['driver' => 'local', 'root' => $directory.'/artifacts', 'visibility' => 'private', 'throw' => true], 'signatures.artifact_disk' => 'race', 'signatures.seal_key_path' => $directory.'/seal.json', 'signatures.seal_public_fingerprint' => hash('sha256', $public)]);
    DB::purge();
    raceCheck(app()->environment('testing') && DB::connection()->getDatabaseName() === $database, 'Scratch application connection guard failed.');
    raceCheck(Artisan::call('migrate', ['--force' => true, '--no-interaction' => true]) === 0 && Artisan::call('crm:install') === 0, 'Scratch schema installation failed.');
    Queue::fake();
    app()->instance(Pdf::class, new RacePdf);
    $mail = new RaceMail;
    app()->instance(MailGateway::class, $mail);
    $user = User::factory()->create(['name' => 'Noa Cohen', 'email' => 'noa.operator@example.test']);
    $user->assignRole('Employee');
    $user->givePermissionTo((new SignaturesModule)->permissions());
    $summary['cases'][] = raceRun('duplicate acceptance', 'accept', 'accept', raceFixture($user, $mail), 'finalizing', 1);
    $summary['cases'][] = raceRun('acceptance wins cancellation', 'accept', 'cancel', raceFixture($user, $mail), 'finalizing', 1);
    $summary['cases'][] = raceRun('cancellation wins acceptance', 'cancel', 'accept', raceFixture($user, $mail), 'cancelled', 0);
    $expired = raceFixture($user, $mail);
    $expired['clock'] = CarbonImmutable::parse($expired['expires_at'])->addSecond();
    $summary['cases'][] = raceRun('expiry wins acceptance at deadline', 'expire', 'accept', $expired, 'expired', 0);
    $summary['cases'][] = raceRun('recipient acceptance unique index', 'insert', 'insert', raceFixture($user, $mail), 'sent', 1);
    $summary['passed'] = true;
    $exit = 0;
} catch (Throwable $error) {
    $summary['error_type'] = get_class($error);
    // No exception text, SQL, credentials, link tokens, codes or private document content is emitted.
    $summary['stage_failed'] = $error instanceof RaceFailure ? $error->getMessage() : 'Synthetic concurrency execution failed.';
} finally {
    if ($created) {
        if (class_exists(DB::class) && isset($app)) {
            DB::purge();
        }
        try {
            raceDocker(['exec', '-i', $container, 'sh', '-c', 'exec psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres'], 'DROP DATABASE "'.$database.'" WITH (FORCE);');
            $summary['scratch_database_removed'] = true;
        } catch (Throwable) {
            $summary['scratch_database_removed'] = false;
            $exit = 1;
        }
    }
    if ($directory !== null && is_dir($directory) && str_starts_with(basename($directory), 'signature-race-')) {
        (new Filesystem)->deleteDirectory($directory);
    }
}
echo json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
exit($exit);
