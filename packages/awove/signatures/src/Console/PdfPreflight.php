<?php

namespace Awove\Signatures\Console;

use Awove\Signatures\Services\Pdf;
use Illuminate\Console\Command;

class PdfPreflight extends Command
{
    protected $signature = 'signatures:pdf-preflight';

    protected $description = 'Check PDF worker protocol, reviewed package versions, native typography and pinned fonts';

    public function handle(Pdf $pdf): int
    {
        try {
            $this->line(json_encode($pdf->preflight(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (\Throwable) {
            $this->error('PDF runtime is not ready. Check its sandbox, locked dependencies and pinned fonts. No signing request may be sent.');

            return self::FAILURE;
        }
    }
}
