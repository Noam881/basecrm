<?php

use App\Models\User;
use Awove\Core\Installation;
use Awove\Core\Models\Company;
use Awove\Core\Models\Contact;
use Awove\Signatures\Models\Acceptance;
use Awove\Signatures\Models\SignatureRequest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;

/** Strictly isolated synthetic Signatures browser fixtures; never loads an example or live installation. */
require dirname(__DIR__, 4).'/vendor/autoload.php';
$app = require dirname(__DIR__, 4).'/bootstrap/app.php';
$app->loadEnvironmentFrom('.env.signatures-acceptance');
$app->make(Kernel::class)->bootstrap();
$project = $argv[2] ?? '';
$action = $argv[1] ?? '';
if (! in_array($project, ['desktop', 'mobile'], true) || ! in_array($action, ['reset', 'clean', 'inspect'], true)) {
    throw new RuntimeException('Use reset|clean|inspect and desktop|mobile only.');
}
$db = DB::connection();
$actual = $db->selectOne('SELECT current_database() AS database_name, current_user AS database_user');
$manifest = Installation::manifest();
if (! app()->environment('local') || config('core.installation') !== 'signatures-acceptance'
    || config('database.default') !== 'pgsql' || $db->getConfig('host') !== '127.0.0.1' || (int) $db->getConfig('port') !== 55438
    || $actual->database_name !== 'base_signatures_acceptance' || $actual->database_user !== 'base_signatures_acceptance'
    || config('app.url') !== 'http://127.0.0.1:8122' || config('mail.default') !== 'smtp'
    || config('mail.mailers.smtp.host') !== '127.0.0.1' || (int) config('mail.mailers.smtp.port') !== 1028
    || $manifest['modules'] !== ['signatures'] || ! str_starts_with(storage_path(), '/private/tmp/basecrm-signatures-acceptance-')) {
    throw new RuntimeException('Refusing to use anything except the dedicated loopback synthetic Signatures installation.');
}
$allowed = ['staff-desktop@signatures.example.test', 'staff-mobile@signatures.example.test'];
if (User::whereNotIn('email', $allowed)->exists()
    || Contact::whereRaw("email NOT LIKE '%@signatures.example.test'")->orWhereNull('email')->exists()
    || Company::whereRaw("email NOT LIKE '%@signatures.example.test'")->orWhereNull('email')->exists()) {
    throw new RuntimeException('An unrelated identity exists. No cleanup or fixture changes were made.');
}
if ($action === 'inspect') {
    $requests = SignatureRequest::orderBy('created_at')->get()->map(fn ($r) => [
        'id' => $r->id, 'status' => $r->status, 'version' => $r->version, 'recipients' => $r->recipients->map(fn ($p) => ['role' => $p->role, 'status' => $p->status])->all(),
        'acceptances' => Acceptance::where('request_id', $r->id)->count(),
        'artifacts' => $r->artifacts()->get(['id', 'kind', 'revision', 'sha256'])->toArray(),
    ])->all();
    echo json_encode(['pdf_python' => config('signatures.pdf_python'), 'requests' => $requests], JSON_THROW_ON_ERROR).PHP_EOL;
    exit;
}
// Only this newly created installation namespace belongs to the browser fixtures.
// HTTP PHP and CLI can initialize storage differently; clean both exact guarded roots.
$artifactRoots = array_unique([
    base_path('storage/installations/signatures-acceptance/private/signatures/artifacts'),
    storage_path('installations/signatures-acceptance/private/signatures/artifacts'),
]);
$artifactFiles = [];
foreach ($artifactRoots as $directory) {
    if (! is_dir($directory)) {
        continue;
    }
    if (is_link($directory) || is_link(dirname($directory))) {
        throw new RuntimeException('Fixture artifact cleanup refuses symlinks.');
    }
    foreach (new DirectoryIterator($directory) as $file) {
        if ($file->isDot()) {
            continue;
        }
        if ($file->isLink() || ! $file->isFile() || ! preg_match('/^[a-f0-9-]{36}\.enc$/D', $file->getFilename())) {
            throw new RuntimeException('An unrelated file exists; fixture artifact cleanup was refused.');
        }
        $artifactFiles[] = $file->getPathname();
    }
}
foreach ($artifactFiles as $file) {
    if (! unlink($file)) {
        throw new RuntimeException('Fixture ciphertext cleanup failed.');
    }
}
// All rows in this separate database are disposable. The exact database, role, owner identities,
// loopback mail transport and external private storage were verified above before any mutation.
$tables = $db->select("SELECT tablename FROM pg_tables WHERE schemaname='public' AND tablename <> 'migrations'");
if ($tables) {
    $names = array_map(fn ($t) => '"'.str_replace('"', '""', $t->tablename).'"', $tables);
    $db->statement('TRUNCATE TABLE '.implode(',', $names).' RESTART IDENTITY CASCADE');
}
Artisan::call('crm:install');
if ($action === 'clean') {
    echo json_encode(['cleaned' => true, 'database' => 'base_signatures_acceptance']).PHP_EOL;
    exit;
}
foreach (['desktop', 'mobile'] as $variant) {
    $u = User::factory()->create(['name' => $variant === 'desktop' ? 'Noa Cohen' : 'Eli Levi', 'email' => 'staff-'.$variant.'@signatures.example.test', 'email_verified_at' => now(), 'active' => true]);
    $u->assignRole('Administrator');
    $u->givePermissionTo(Permission::all());
}
$u = User::where('email', 'staff-'.$project.'@signatures.example.test')->firstOrFail();
$company = Company::create(['name' => 'Cedar Lantern Studio', 'search_key' => 'cedar lantern studio', 'email' => 'office-'.$project.'@signatures.example.test', 'phone' => '+972505550101', 'registration_number' => '515555555', 'created_by' => $u->id]);
$contact = Contact::create(['name' => 'Yael Levi', 'search_key' => 'yael levi', 'email' => 'yael-'.$project.'@signatures.example.test', 'phone' => '+972505550102', 'company_id' => $company->id, 'created_by' => $u->id]);
echo json_encode(['staff_email' => $u->email, 'contact_id' => $contact->id, 'company_id' => $company->id, 'first_email' => $contact->email, 'second_email' => 'oren-'.$project.'@signatures.example.test'], JSON_THROW_ON_ERROR).PHP_EOL;
