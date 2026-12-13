<?php

namespace App\Console\Commands;

use App\Services\SantunanSourceBackfillService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class BackfillSantunanSourcesCommand extends Command
{
    protected $signature = 'santunan:sources-backfill {--apply : Tulis source_id setelah persetujuan pemilik} {--mapping= : JSON mapping alias yang sudah ditinjau}';
    protected $description = 'Inventaris Source (default read-only); backfill eksplisit tanpa mengubah label, nomor, usia, atau verifikasi';

    public function handle(SantunanSourceBackfillService $service): int
    {
        try {
            if (! $this->option('apply')) {
                $this->line(json_encode($service->report(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $this->info('DRY RUN. Tidak ada perubahan database.');
                return self::SUCCESS;
            }
            $mapping = null;
            if ($path = $this->option('mapping')) {
                if (! is_file($path) || ! is_readable($path)) { throw new \RuntimeException('File mapping tidak dapat dibaca.'); }
                $mapping = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($mapping) || ! array_key_exists('sources', $mapping)) { throw new \RuntimeException('Mapping harus memiliki sources.'); }
            }
            $this->line(json_encode($service->apply($mapping), JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (ValidationException $error) {
            foreach ($error->errors() as $messages) { foreach ($messages as $message) { $this->error($message); } }
            return self::FAILURE;
        } catch (\JsonException|\RuntimeException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
    }
}
