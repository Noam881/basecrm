<?php

namespace Tests\Unit;

use Awove\Core\Imports\DocumentTransfer;
use Awove\Core\Imports\DocumentTransferStorage;
use Awove\Core\Imports\EncryptedIntake;
use Awove\Core\Imports\EncryptedUploadedFile;
use Awove\Core\Models\Document;
use Awove\Core\Services\Documents;
use Awove\Finance\History\Files\Attachment;
use Awove\Finance\History\Files\Storage as FinanceStorage;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\EncryptedIntakeFixture;

require_once __DIR__.'/../Support/EncryptedIntakeFixture.php';

class EncryptedIntakeTest extends TestCase
{
    private string $root;

    private string $scratch;

    private $previousContainer;

    private $previousFacade;

    private $previousResolver;

    /** @var list<EncryptedIntake> */
    private array $intakes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $this->previousFacade = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();
        Model::unsetConnectionResolver();
        $this->root = realpath(sys_get_temp_dir()).'/encrypted-intake-fixture-'.bin2hex(random_bytes(10));
        EncryptedIntakeFixture::application($this->root);
        $this->scratch = $this->root.'/cipher-only';
        mkdir($this->scratch, 0700);
    }

    protected function tearDown(): void
    {
        foreach ($this->intakes as $intake) {
            $intake->close();
        }
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->previousFacade);
        Container::setInstance($this->previousContainer);
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        }
        (new Filesystem)->deleteDirectory($this->root);
        parent::tearDown();
    }

    private function intake(string $bytes, string $name = 'Shira Levi proposal.pdf', ?string $directory = null): EncryptedIntake
    {
        $intake = EncryptedIntake::fromBytes($bytes, $name, $directory ?? $this->scratch);
        $this->intakes[] = $intake;

        return $intake;
    }

    private function bytes(string $kind): string
    {
        if ($kind === 'pdf') {
            return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% Fictional Shira Levi proposal only.\n%%EOF\n";
        }
        if ($kind === 'txt') {
            return str_repeat("Fictional Tamar Cohen meeting note.\n", 7000);
        }
        if ($kind === 'html') {
            return '<!doctype html><html><body>Fictional Noa Cohen note</body></html>';
        }
        if ($kind === 'ole') {
            // Fictional CFB header/directory, not a real customer's legacy document.
            $header = hex2bin('d0cf11e0a1b11ae1').str_repeat("\0", 16).pack('v*', 0x003E, 3, 0xFFFE, 9, 6).str_repeat("\0", 6)
                .pack('V*', 0, 1, 1, 0, 4096, 0xFFFFFFFE, 0, 0xFFFFFFFE, 0).pack('V', 0);
            $header = str_pad($header, 512, "\xff");

            return $header.str_repeat("\0", 512).str_pad(mb_convert_encoding('WordDocument', 'UTF-16LE', 'UTF-8'), 4096, "\0");
        }
        $path = $this->root.'/fictional-package.zip';
        $zip = new \ZipArchive;
        self::assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        if ($kind === 'zip') {
            $zip->addFromString('fictional-note.txt', 'Fictional ordinary archive.');
        } else {
            $word = $kind === 'docx';
            $part = $word ? '/word/document.xml' : '/xl/workbook.xml';
            $type = $word ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="'.$part.'" ContentType="'.$type.'"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="'.ltrim($part, '/').'"/></Relationships>');
            $zip->addFromString(ltrim($part, '/'), $word ? '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Fictional Shira Levi proposal</w:t></w:r></w:p></w:body></w:document>' : '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets/></workbook>');
        }
        $zip->close();

        return file_get_contents($path);
    }

    public static function nativeFormats(): array
    {
        return ['pdf' => ['pdf', 'Shira Levi proposal.pdf'], 'text' => ['txt', 'Tamar Cohen notes.txt'], 'docx' => ['docx', 'Noa Cohen proposal.docx'],
            'xlsx' => ['xlsx', 'Cohen Studio workbook.xlsx'], 'legacy-ole' => ['ole', 'Yael Levi proposal.doc'],
            'disguised-html' => ['html', 'Shira Levi notes.txt'], 'disguised-archive' => ['zip', 'Noa Cohen proposal.docx']];
    }

    #[DataProvider('nativeFormats')]
    public function test_matches_actual_native_mime_size_checksum_and_policy_without_declared_mime_trust(string $kind, string $name): void
    {
        $bytes = $this->bytes($kind);
        $baselinePath = $this->root.'/baseline-'.bin2hex(random_bytes(6));
        file_put_contents($baselinePath, $bytes);
        $baseline = new UploadedFile($baselinePath, $name, 'application/pdf', UPLOAD_ERR_OK, true);
        $intake = $this->intake($bytes, $name);
        $file = $intake->file();
        self::assertInstanceOf(UploadedFile::class, $file);
        self::assertTrue($file->isValid());
        self::assertNotSame(EncryptedUploadedFile::class, (new \ReflectionMethod($file, 'isValid'))->getDeclaringClass()->getName());
        self::assertSame($name, $file->getClientOriginalName());
        self::assertSame(strlen($bytes), $file->getSize());
        self::assertSame($baseline->getMimeType(), $file->getMimeType(), 'Native finfo_file and the authenticated RAM MIME detector must agree.');
        self::assertSame(hash('sha256', $bytes), hash_file('sha256', $file->getRealPath()));
        $inspect = static function (UploadedFile $input): array {
            try {
                return ['accepted' => true, 'info' => (new Documents)->inspectFile($input)];
            } catch (ValidationException $error) {
                return ['accepted' => false, 'validation_fields' => array_keys($error->errors())];
            }
        };
        self::assertSame($inspect($baseline), $inspect($file));
        if (in_array($kind, ['pdf', 'txt', 'docx', 'xlsx'], true)) {
            self::assertTrue($inspect($file)['accepted']);
        }
        if (in_array($kind, ['html', 'zip'], true)) {
            self::assertFalse($inspect($file)['accepted']);
        }
    }

    public function test_cipher_scratch_is_private_randomized_and_contains_no_original_name_or_plaintext(): void
    {
        $bytes = $this->bytes('txt');
        $first = $this->intake($bytes, 'Tamar Cohen notes.txt');
        $second = $this->intake($bytes, 'Tamar Cohen notes.txt');
        $paths = glob($this->scratch.'/*');
        self::assertCount(2, $paths);
        self::assertNotSame($first->file()->getRealPath(), $second->file()->getRealPath());
        self::assertNotSame(file_get_contents($paths[0]), file_get_contents($paths[1]));
        foreach ($paths as $path) {
            self::assertSame(0600, fileperms($path) & 0777);
            self::assertStringNotContainsString('Tamar', basename($path));
            self::assertGreaterThan(strlen($bytes), filesize($path));
            self::assertStringNotContainsString('Fictional Tamar Cohen meeting note.', file_get_contents($path));
        }
        self::assertTrue($first->close());
        self::assertTrue($second->close());
        self::assertSame([], glob($this->scratch.'/*'));
    }

    public function test_stream_seeks_across_authenticated_frames_and_never_supports_writes(): void
    {
        $bytes = $this->bytes('txt');
        $intake = $this->intake($bytes, 'Tamar Cohen notes.txt');
        $uri = $intake->file()->getRealPath();
        $stream = fopen($uri, 'rb');
        try {
            foreach ([0, 65535, 65536, 131069, strlen($bytes) - 12] as $offset) {
                self::assertSame(0, fseek($stream, $offset));
                self::assertSame(substr($bytes, $offset, 12), stream_get_contents($stream, 12));
            }
            self::assertSame(0, fseek($stream, -12, SEEK_END));
            self::assertSame(substr($bytes, -12), stream_get_contents($stream));
        } finally {
            fclose($stream);
        }
        foreach (['wb', 'ab', 'r+b', 'x+b'] as $mode) {
            self::assertFalse(@fopen($uri, $mode));
        }
        self::assertFalse(@fopen($uri.'-unknown', 'rb'));
        self::assertSame(hash('sha256', $bytes), hash_file('sha256', $uri));
    }

    public function test_close_revokes_php_buffered_plaintext_and_only_its_own_active_streams(): void
    {
        $bytes = $this->bytes('txt');
        $first = $this->intake($bytes, 'Noa Cohen notes.txt');
        $second = $this->intake($bytes, 'Yael Levi notes.txt');
        $file = $first->file();
        $uri = $file->getRealPath();
        $stream = fopen($uri, 'rb');
        $other = fopen($second->file()->getRealPath(), 'rb');
        self::assertSame(substr($bytes, 0, 1), fread($stream, 1));
        self::assertSame(substr($bytes, 0, 1), fread($other, 1));
        self::assertTrue($first->close());
        self::assertFalse(is_resource($stream), 'Closing the owner must also discard PHP buffered plaintext.');
        self::assertIsResource($other);
        self::assertSame(substr($bytes, 1, 20), fread($other, 20));
        self::assertFalse($file->getRealPath());
        self::assertFalse(@fopen($uri, 'rb'));
        self::assertTrue($first->close());
        fclose($other);
    }

    public static function corruptions(): array
    {
        return ['last-frame-tag' => ['tag'], 'truncated-object' => ['truncate']];
    }

    #[DataProvider('corruptions')]
    public function test_authenticates_the_entire_object_before_releasing_one_plaintext_byte(string $change): void
    {
        $intake = $this->intake($this->bytes('txt'), 'Noa Cohen notes.txt');
        $file = $intake->file();
        $uri = $file->getRealPath();
        $path = glob($this->scratch.'/*')[0];
        $cipher = fopen($path, 'r+b');
        if ($change === 'truncate') {
            ftruncate($cipher, filesize($path) - 1);
        } else {
            fseek($cipher, -1, SEEK_END);
            $last = fread($cipher, 1);
            fseek($cipher, -1, SEEK_END);
            fwrite($cipher, chr(ord($last) ^ 1));
        }
        fclose($cipher);
        $plaintext = '';
        $stream = false;
        try {
            $stream = @fopen($uri, 'rb');
            if (is_resource($stream)) {
                $plaintext = @fread($stream, 1);
            }
        } catch (\RuntimeException) {
            // A fixed failure at open is also a complete refusal.
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        self::assertContains($plaintext, ['', false], 'A late corrupt frame must fail before the first byte.');
        $refused = false;
        try {
            (new Documents)->inspectFile($file);
        } catch (\RuntimeException) {
            $refused = true;
        }
        self::assertTrue($refused, 'Native file inspection must reject modified ciphertext.');
        self::assertTrue($intake->close());
        self::assertSame([], glob($this->scratch.'/*'));
    }

    public static function nativeStores(): array
    {
        return ['core' => [false], 'finance' => [true]];
    }

    #[DataProvider('nativeStores')]
    public function test_copies_exact_bytes_through_real_native_core_and_finance_journal_storage(bool $finance): void
    {
        $bytes = $this->bytes('pdf');
        $intake = $this->intake($bytes);
        $file = $intake->file();
        $info = (new Documents)->inspectFile($file);
        $storage = $finance ? new FinanceStorage : new DocumentTransferStorage;
        $id = '11111111-1111-4111-8111-111111111111';
        $attributes = ['id' => $id, 'storage_boundary' => $storage->boundary(), 'private_path' => $storage->path($id, 'pdf'),
            'original_name' => $info['name'], 'size_bytes' => $info['size'], 'sha256' => $info['sha256'], 'state' => 'reserved'];
        $row = $finance ? new Attachment($attributes) : new DocumentTransfer($attributes);
        $storage->copyExclusive($row, $file);
        self::assertSame(['exists' => true, 'bytes_match' => true], $storage->inspect($row));
        $retained = $this->root.'/retained/'.$attributes['private_path'];
        self::assertSame($bytes, file_get_contents($retained));
        self::assertSame(0600, fileperms($retained) & 0777);
        self::assertTrue($intake->close());
        self::assertSame([], glob($this->scratch.'/*'));
        self::assertSame($bytes, file_get_contents($retained), 'Only transient scratch is encrypted; native intended storage remains exact.');
        if (! $finance) {
            (new Documents)->verifyStored(new Document(['private_path' => $attributes['private_path'], 'size_bytes' => $info['size'], 'sha256' => $info['sha256']]));
        } else {
            $stream = $storage->openVerified($row);
            self::assertSame($bytes, stream_get_contents($stream));
            fclose($stream);
        }
    }

    public function test_refuses_serialization_cloning_and_foreign_scratch_cleanup(): void
    {
        $intake = $this->intake($this->bytes('pdf'));
        foreach ([$intake, $intake->file()] as $capability) {
            try {
                serialize($capability);
                self::fail('A process-private key/capability must not be serializable.');
            } catch (\Throwable $error) {
                self::assertNotInstanceOf(AssertionFailedError::class, $error);
            }
        }
        try {
            $copy = clone $intake;
            unset($copy);
            self::fail('A process-private owner must not be clonable.');
        } catch (\Throwable $error) {
            self::assertNotInstanceOf(AssertionFailedError::class, $error);
        }
        $path = glob($this->scratch.'/*')[0];
        rename($path, $this->root.'/original-owned-cipher.enc');
        file_put_contents($path, 'Fictional unrelated file.');
        chmod($path, 0600);
        self::assertFalse($intake->close());
        self::assertSame('Fictional unrelated file.', file_get_contents($path));
        self::assertFalse($intake->isOpen());
    }

    public function test_refuses_public_world_readable_and_symlinked_scratch_directories(): void
    {
        $world = $this->root.'/world';
        mkdir($world, 0755);
        chmod($world, 0755);
        $link = $this->root.'/alias';
        symlink($this->scratch, $link);
        foreach ([$this->root.'/public', $this->root.'/storage/app/public', $world, $link] as $directory) {
            $refused = false;
            try {
                $this->intake($this->bytes('pdf'), 'Noa Cohen proposal.pdf', $directory);
            } catch (\RuntimeException) {
                $refused = true;
            }
            self::assertTrue($refused, 'Unsafe scratch must be refused.');
            self::assertSame([], glob($directory.'/*.enc'));
        }
        self::assertSame(0755, fileperms($world) & 0777);
    }

    /** @return resource */
    private function child(string $body, string $input = '')
    {
        $path = $this->root.'/child-'.bin2hex(random_bytes(6)).'.php';
        $header = "<?php\nrequire ".var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).";\nrequire ".var_export(dirname(__DIR__).'/Support/EncryptedIntakeFixture.php', true).";\n";
        file_put_contents($path, $header.$body);
        chmod($path, 0600);
        $proc = proc_open([PHP_BINARY, '-d', 'memory_limit=384M', '-d', 'display_errors=0', '-d', 'log_errors=0', $path, $this->root.'/child-app', $this->scratch],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, ['PATH' => '/usr/bin:/bin', 'PAO_DISABLE' => '1']);
        self::assertIsResource($proc);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $GLOBALS['encrypted_intake_child_pipes'] = $pipes;

        return $proc;
    }

    private function childResult($proc, int $seconds = 90): array
    {
        $pipes = $GLOBALS['encrypted_intake_child_pipes'];
        $out = $err = '';
        $deadline = microtime(true) + $seconds;
        $exit = null;
        try {
            do {
                $out .= stream_get_contents($pipes[1]);
                $err .= stream_get_contents($pipes[2]);
                self::assertLessThanOrEqual(65536, strlen($out) + strlen($err));
                $status = proc_get_status($proc);
                if (! $status['running']) {
                    $exit = $status['exitcode'];
                    break;
                }
                self::assertLessThan($deadline, microtime(true), 'Owned fictional child timed out.');
                usleep(100000);
            } while (true);
        } finally {
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $closed = proc_close($proc);
            $exit ??= $closed;
            unset($GLOBALS['encrypted_intake_child_pipes']);
        }
        self::assertSame(0, $exit, 'Fictional child failed: '.$err.' output='.$out);

        return json_decode($out, true, 16, JSON_THROW_ON_ERROR);
    }

    public function test_default_intake_is_private_and_serialization_refusal_includes_readers(): void
    {
        $intake = EncryptedIntake::fromBytes($this->bytes('pdf'), 'Shira Levi proposal.pdf');
        $this->intakes[] = $intake;
        $paths = glob($this->root.'/storage/framework/encrypted-imports/*');
        self::assertCount(1, $paths);
        self::assertSame(0700, fileperms(dirname($paths[0])) & 0777);
        $file = $intake->file();
        $stream = fopen($file->getRealPath(), 'rb');
        $wrapper = stream_get_meta_data($stream)['wrapper_data'];
        foreach ([$intake, $file, $wrapper] as $capability) {
            $class = $capability::class;
            try {
                $decoded = @unserialize('O:'.strlen($class).':"'.$class.'":0:{}', ['allowed_classes' => [$class]]);
                self::assertFalse($decoded, 'Crafted persistence cannot recreate an uninitialized owner or readable capability.');
            } catch (\Throwable $error) {
                self::assertNotInstanceOf(AssertionFailedError::class, $error);
            }
            foreach (['serialize', 'clone'] as $operation) {
                try {
                    if ($operation === 'serialize') {
                        serialize($capability);
                    } else {
                        $copy = clone $capability;
                        unset($copy);
                    }
                    self::fail('Per-process key/capability/reader must refuse persistence and cloning.');
                } catch (\Throwable $error) {
                    self::assertNotInstanceOf(AssertionFailedError::class, $error);
                }
            }
        }
        fclose($stream);
        self::assertTrue($intake->close());
        self::assertSame([], glob(dirname($paths[0]).'/*'));
    }

    public function test_native_maximum_100_mib_is_bounded_under_the_384_mib_operator_limit(): void
    {
        $proc = $this->child(<<<'PHP'
Tests\Support\EncryptedIntakeFixture::application($argv[1]);
$stage = 'source_bytes'; $done = false; $reserve = str_repeat('R', 65536);
register_shutdown_function(static function () use (&$stage, &$done, &$reserve): void {
    if (!$done) { $reserve = ''; $last = error_get_last(); echo json_encode(['ok'=>false,'stage'=>$stage,'fatal_memory'=>str_contains($last['message']??'', 'Allowed memory size')]); }
});
$bytes = str_repeat(str_pad("Fictional Shira Levi note.\n", 32, ' '), 3276800);
$expected = hash('sha256', $bytes);
$stage = 'encrypt';
$intake = Awove\Core\Imports\EncryptedIntake::fromBytes($bytes, 'Tamar Cohen notes.txt', $argv[2]);
unset($bytes);
$failure = null; $actualSize = null; $actualMime = null;
try {
    $file = $intake->file(); $actualSize = $file->getSize(); $actualMime = $file->getMimeType();
    $stage = 'native_mime_and_checksum';
    $info = (new Awove\Core\Services\Documents)->inspectFile($intake->file());
    $ok = $info['size'] === 104857600 && $info['sha256'] === $expected && $info['mime'] === 'text/plain';
} catch (Throwable $error) { $failure = get_class($error); } finally { $intake->close(); }
if ($failure !== null) { $done = true; echo json_encode(['ok'=>false,'stage'=>$stage,'error_class'=>$failure,'actual_size'=>$actualSize,'actual_mime'=>$actualMime]);exit(1); }
$stage = 'oversize_refusal';
$oversizedRefused = false;
try { Awove\Core\Imports\EncryptedIntake::fromBytes(str_repeat('B', 104857601), 'Noa Cohen notes.txt', $argv[2]); }
catch (RuntimeException) { $oversizedRefused = true; }
$done = true; echo json_encode(['ok'=>$ok,'oversized_refused'=>$oversizedRefused,'peak_bytes'=>memory_get_peak_usage(true),'scratch_files'=>count(glob($argv[2].'/*'))]);
PHP);
        $result = $this->childResult($proc);
        self::assertTrue($result['ok']);
        self::assertTrue($result['oversized_refused']);
        self::assertLessThan(384 * 1024 * 1024, $result['peak_bytes']);
        self::assertSame(0, $result['scratch_files']);
    }

    public function test_sigkill_leaves_only_ciphertext_without_a_cross_process_recovery_capability(): void
    {
        $proc = $this->child(<<<'PHP'
Tests\Support\EncryptedIntakeFixture::application($argv[1]);
$intake = Awove\Core\Imports\EncryptedIntake::fromBytes(str_repeat("Fictional Shira Levi note.\n", 6000), 'Shira Levi notes.txt', $argv[2]);
echo json_encode(['ready'=>true,'uri'=>$intake->file()->getRealPath()])."\n";
fflush(STDOUT);
sleep(30);
PHP);
        $pipes = $GLOBALS['encrypted_intake_child_pipes'];
        $raw = '';
        $deadline = microtime(true) + 10;
        try {
            while (! str_contains($raw, "\n")) {
                $raw .= stream_get_contents($pipes[1]);
                self::assertLessThan(4096, strlen($raw));
                self::assertLessThan($deadline, microtime(true), 'Fictional child never sealed its intake.');
                usleep(10000);
            }
            $ready = json_decode(trim($raw), true, 8, JSON_THROW_ON_ERROR);
            self::assertTrue($ready['ready']);
            self::assertTrue(proc_get_status($proc)['running']);
            self::assertTrue(proc_terminate($proc, 9));
        } finally {
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            unset($GLOBALS['encrypted_intake_child_pipes']);
        }
        $leftovers = glob($this->scratch.'/*');
        self::assertCount(1, $leftovers);
        self::assertSame(0600, fileperms($leftovers[0]) & 0777);
        self::assertStringNotContainsString('Fictional Shira Levi note.', file_get_contents($leftovers[0]));
        self::assertNull(EncryptedIntake::resolve($ready['uri']));
        self::assertFalse(@fopen($ready['uri'], 'rb'));
        $fresh = $this->intake($this->bytes('pdf'));
        self::assertTrue($fresh->close());
        self::assertFileExists($leftovers[0], 'A new job must not adopt or remove another process\'s ciphertext.');
    }

    public function test_default_directory_supports_only_the_trusted_symlinked_storage_root(): void
    {
        $target = $this->root.'/persistent-storage';
        rename($this->root.'/storage', $target);
        symlink($target, $this->root.'/storage');
        $intake = EncryptedIntake::fromBytes($this->bytes('pdf'), 'Noa Cohen proposal.pdf');
        $this->intakes[] = $intake;
        $file = $intake->file();
        self::assertSame(hash('sha256', $this->bytes('pdf')), hash_file('sha256', $file->getRealPath()));
        self::assertCount(1, glob($target.'/framework/encrypted-imports/*'));
        self::assertTrue($intake->close());
        self::assertSame([], glob($target.'/framework/encrypted-imports/*'));
        self::assertTrue(unlink($this->root.'/storage'));
    }

    public function test_default_directory_refuses_storage_symlink_that_resolves_inside_public(): void
    {
        rename($this->root.'/storage', $this->root.'/original-storage');
        mkdir($this->root.'/public/framework', 0700);
        symlink($this->root.'/public', $this->root.'/storage');
        $refused = false;
        try {
            EncryptedIntake::fromBytes($this->bytes('pdf'), 'Noa Cohen proposal.pdf');
        } catch (\RuntimeException) {
            $refused = true;
        } finally {
            unlink($this->root.'/storage');
        }
        self::assertTrue($refused, 'Canonicalized default storage must still refuse a public destination.');
        self::assertSame([], glob($this->root.'/public/framework/encrypted-imports/*.enc'));
    }

    public function test_diagnostics_cannot_export_the_synthetic_job_key_capability_or_cached_plaintext(): void
    {
        $bytes = $this->bytes('txt');
        $intake = $this->intake($bytes, 'Tamar Cohen notes.txt');
        $file = $intake->file();
        $uri = $file->getRealPath();
        $stream = fopen($uri, 'rb');
        self::assertSame(substr($bytes, 0, 1), fread($stream, 1));
        $reader = stream_get_meta_data($stream)['wrapper_data'];
        // Synthetic test job only: inspect secret values without adding a production key seam.
        $keyHolder = (new \ReflectionProperty($intake, 'key'))->getValue($intake);
        $capHolder = (new \ReflectionProperty($intake, 'capability'))->getValue($intake);
        self::assertInstanceOf(\SensitiveParameterValue::class, $keyHolder);
        self::assertInstanceOf(\SensitiveParameterValue::class, $capHolder);
        $key = $keyHolder->getValue();
        $capability = $capHolder->getValue();
        unset($keyHolder, $capHolder);
        $needles = [$key, bin2hex($key), var_export($key, true), $capability, $uri, 'Fictional Tamar Cohen meeting note.'];
        foreach ([$intake, $file, $reader] as $object) {
            ob_start();
            try {
                var_dump($object);
                $dump = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            foreach ([var_export($object, true), $dump, json_encode($object, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)] as $diagnostic) {
                self::assertIsString($diagnostic);
                foreach ($needles as $needle) {
                    self::assertFalse(str_contains($diagnostic, $needle), 'A diagnostic representation exposed synthetic secret material.');
                }
            }
        }
        unset($needles, $capability);
        sodium_memzero($key);
        fclose($stream);
        self::assertTrue($intake->close());
    }
}
