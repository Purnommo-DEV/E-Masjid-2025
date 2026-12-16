<?php

namespace App\Services;

use App\Models\SantunanParticipation;
use App\Support\SantunanExportName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use IntlDateFormatter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class SantunanRamadhanExportService
{
    private const LAST_COLUMN = 'L';

    private const SHEETS = [
        'dhuafa' => 'DHUAFA',
        'yatim_dhuafa' => 'YATIM YANG DHUAFA',
    ];

    public function __construct(
        private readonly SantunanAgeValidationService $ages,
        private readonly SantunanParticipationQueryService $participations,
    )
    {
    }

    /**
     * @return array{spreadsheet: Spreadsheet, filename: string, record_count: int}
     */
    public function create(string $source, int $year, array $filters = []): array
    {
        $setting = $this->ages->settingForYear($year);
        $filters = array_merge($filters, ['tahun' => $year, 'sumber_informasi' => $source]);
        $records = $this->participations->apply($this->participations->withRegistrationYear($this->participations->query()), $filters, $setting)
            ->whereIn('santunan_participations.kategori', array_keys(self::SHEETS))
            ->get();

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator(config('app.name'))
            ->setTitle('Data Peserta Santunan Yatim Dhuafa')
            ->setSubject('Santunan Ramadhan - '.$source)
            ->setCustomProperty('santunan_year', $year);

        $periodHeading = $this->periodHeading($records);
        $couponNumber = 1;

        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('PENERIMA');
        $this->configureSheet($sheet);
        $lastRow = $this->writeReport($sheet, $records, $source, $periodHeading, $couponNumber, $setting);
        $this->configurePrintLayout($sheet, $lastRow);

        $spreadsheet->setActiveSheetIndex(0);

        return [
            'spreadsheet' => $spreadsheet,
            'filename' => $this->filename($source, $records),
            'record_count' => $records->count(),
        ];
    }

    /**
     * @return array{spreadsheet: Spreadsheet, filename: string, record_count: int, source_count: int}
     */
    public function createAll(?int $year = null, array $filters = []): array
    {
        $year ??= now()->year;
        $setting = $this->ages->settingForYear($year);
        $filters = array_merge($filters, ['tahun' => $year]);
        $records = $this->participations->apply($this->participations->withRegistrationYear($this->participations->query()), $filters, $setting)
            ->whereIn('santunan_participations.kategori', array_keys(self::SHEETS))
            ->whereNotNull('santunan_participations.sumber_informasi')
            ->where('santunan_participations.sumber_informasi', '!=', '')
            ->orderByRaw('CASE WHEN santunan_participations.sumber_informasi = ? THEN 0 ELSE 1 END', ['Pak Indra'])
            ->orderBy('santunan_participations.sumber_informasi')
            ->get();

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator(config('app.name'))
            ->setTitle('Data Peserta Santunan Yatim Dhuafa - Semua Sumber')
            ->setSubject('Santunan Ramadhan - Semua Sumber')
            ->setCustomProperty('santunan_year', $year);

        $couponNumber = 1;
        $usedSheetNames = [];
        $sources = $records->pluck('sumber_informasi')->uniqueStrict()->values();

        foreach ($sources as $sourceIndex => $source) {
            $sourceRecords = $records->whereStrict('sumber_informasi', $source)->values();
            $sheet = $sourceIndex === 0
                ? $spreadsheet->getActiveSheet()
                : $spreadsheet->createSheet();
            $sheet->setTitle($this->uniqueSheetName($source, $usedSheetNames));
            $this->configureSheet($sheet);
            $lastRow = $this->writeReport(
                $sheet,
                $sourceRecords,
                $source,
                $this->periodHeading($sourceRecords),
                $couponNumber,
                $setting,
            );
            $this->configurePrintLayout($sheet, $lastRow);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return [
            'spreadsheet' => $spreadsheet,
            'filename' => $this->allSourcesFilename($records),
            'record_count' => $records->count(),
            'source_count' => $sources->count(),
        ];
    }

    /** Export all matching participants as one continuous table, without grouping. */
    public function createCombined(int $year, array $filters = []): array
    {
        $setting = $this->ages->settingForYear($year);
        $query = $this->participations->withRegistrationYear($this->participations->query());
        $records = $this->participations->apply($query, array_merge($filters, ['tahun' => $year]), $setting)
            ->whereIn('santunan_participations.kategori', array_keys(self::SHEETS))->get();
        $records = $this->sortedRecipients($records);
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()->setCreator(config('app.name'))->setTitle('Data Gabungan Santunan Ramadhan')
            ->setCustomProperty('santunan_year', $year);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Data Gabungan');
        $this->configureSheet($sheet);
        foreach (['A' => 6, 'B' => 30, 'C' => 22, 'D' => 5, 'E' => 14, 'F' => 24, 'G' => 17, 'H' => 25, 'I' => 15, 'J' => 26, 'K' => 26, 'L' => 45, 'M' => 23] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
        $this->writeMergedRow($sheet, 1, 'Santunan Anak Yatim dan Dhuafa — Masjid Raudhatul Jannah', 14, true, 'M');
        $this->writeMergedRow($sheet, 2, 'Export Data Gabungan', 12, true, 'M');
        $this->writeMergedRow($sheet, 3, $setting->periode_ramadhan.' / '.$year.' M', 10, false, 'M');
        $this->writeMergedRow($sheet, 4, 'Total Peserta: '.$records->count().' | Total Yatim: '.$records->where('kategori', 'yatim_dhuafa')->count()
            .' | Total Dhuafa: '.$records->where('kategori', 'dhuafa')->count(), 10, true, 'M');
        $this->writeMergedRow($sheet, 5, 'Tanggal acuan usia: '.$setting->tanggal_acuan->format('d/m/Y'), 9, false, 'M');
        $sheet->fromArray(['NO.', 'NAMA PENERIMA', 'KATEGORI', 'JK', 'TANGGAL LAHIR', 'UMUR',
            'TAHUN TERDAFTAR', 'STATUS VALIDASI USIA', 'RT/RW', 'KETUA RT', 'SUMBER INFORMASI', 'ALAMAT', 'STATUS VERIFIKASI'], null, 'A7');
        $this->styleTableHeader($sheet, 7, 'M');
        $sheet->getRowDimension(7)->setRowHeight(32);
        $row = 8;
        foreach ($records as $index => $record) {
            $evaluation = $this->ages->evaluate($record, $setting);
            $sheet->setCellValue('A'.$row, $index + 1);
            $values = ['B' => $record->nama_lengkap ?: 'Belum diisi', 'C' => self::SHEETS[$record->kategori],
                'D' => $record->jenis_kelamin ?: '-', 'F' => $evaluation['age'] ?? $this->formatAge($record),
                'H' => $evaluation['status'] === SantunanAgeValidationService::OVER_LIMIT ? 'MELEBIHI BATAS UMUR' : $evaluation['label'],
                'I' => filled($record->rt) || filled($record->rw) ? 'RT '.($record->rt ?: '-').' / RW '.($record->rw ?: '-') : '-',
                'J' => SantunanExportName::chairman($record->nama_rt) ?: '-', 'K' => $record->sumber_informasi ?: '-',
                'L' => $record->alamat ?: 'Belum diisi', 'M' => $record->verified_at !== null ? 'Terverifikasi' : 'Belum Terverifikasi'];
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit($column.$row, (string) $value, DataType::TYPE_STRING);
            }
            if ($record->tanggal_lahir) {
                $sheet->setCellValue('E'.$row, ExcelDate::PHPToExcel($record->tanggal_lahir));
                $sheet->getStyle('E'.$row)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } else {
                $sheet->setCellValueExplicit('E'.$row, 'Belum diisi', DataType::TYPE_STRING);
            }
            $sheet->setCellValue('G'.$row, $record->tahun_terdaftar !== null ? (int) $record->tahun_terdaftar : '-');
            $this->styleTableBody($sheet, $row, $row, 'M');
            $lines = 1;
            foreach ($values as $column => $value) {
                $capacity = max(1, (int) ($sheet->getColumnDimension($column)->getWidth() * .8));
                $wrapped = 0;
                foreach (preg_split('/\R/u', (string) $value) as $line) { $wrapped += max(1, (int) ceil(mb_strwidth($line) / $capacity)); }
                $lines = max($lines, $wrapped);
            }
            $sheet->getRowDimension($row)->setRowHeight(min(409, max(32, $lines * 15 + 8)));
            if ($evaluation['status'] === SantunanAgeValidationService::OVER_LIMIT) {
                $sheet->getStyle('A'.$row.':M'.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
            }
            $row++;
        }
        $lastRow = max(7, $row - 1);
        $sheet->setAutoFilter('A7:M'.$lastRow);
        $sheet->freezePane('C8');
        $this->configurePrintLayout($sheet, $lastRow);
        $sheet->getPageSetup()->setFitToPage(true)->setPrintArea('A1:M'.$lastRow)->setRowsToRepeatAtTopByStartAndEnd(7, 7);

        return ['spreadsheet' => $spreadsheet, 'filename' => "Data-Gabungan-Santunan-Ramadhan-{$year}.xlsx", 'record_count' => $records->count()];
    }

    /** @return array{spreadsheet: Spreadsheet, filename: string, record_count: int} */
    public function createRtVerificationForm(int $year, array $filters = []): array
    {
        $setting = $this->ages->settingForYear($year);
        $filters = array_merge($filters, ['tahun' => $year, 'verification' => 'unverified']);
        $records = $this->participations->apply($this->participations->withRegistrationYear($this->participations->query()), $filters, $setting)
            ->whereIn('santunan_participations.kategori', array_keys(self::SHEETS))
            ->orderBy('santunan_participations.sumber_informasi')->get();
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()->setCreator(config('app.name'))
            ->setTitle('Form Verifikasi RT - Santunan Ramadhan')
            ->setCustomProperty('santunan_year', $year);
        $this->writeRtFormSheets($spreadsheet, $records, $year, $setting);
        $spreadsheet->setActiveSheetIndex(0);

        return [
            'spreadsheet' => $spreadsheet,
            'filename' => "Form-Verifikasi-RT-Santunan-Ramadhan-{$year}.xlsx",
            'record_count' => $records->count(),
        ];
    }

    private function writeRtFormSheets(
        Spreadsheet $spreadsheet,
        Collection $records,
        int $year,
        \App\Models\SantunanRamadhanAgeSetting $setting,
    ): void {
        $usedNames = [];
        $sheetIndex = 0;
        $period = "Ramadhan {$this->ramadanHijriYear($year)} H / {$year} M";
        foreach ($records->groupBy('sumber_informasi') as $source => $sourceRecords) {
            foreach ($this->sortedRegionGroups($sourceRecords) as $group) {
                $coordinator = $group->pluck('nama_rt')->filter(fn ($name) => filled($name))
                    ->map(fn ($name) => trim($name))->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->first();
                $sheet = $sheetIndex++ === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
                $sheet->setTitle($this->uniqueSheetName($coordinator ? SantunanExportName::chairman($coordinator) : (string) $source, $usedNames));
                $this->configureRtFormSheet($sheet);
                $lastRow = $this->writeRtFormReport($sheet, $group, (string) $source, $coordinator, $period, $setting);
                $this->configureRtFormPrintLayout($sheet, $lastRow);
            }
        }
        if ($sheetIndex === 0) {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('PENERIMA');
            $this->configureRtFormSheet($sheet);
            $lastRow = $this->writeRtFormReport($sheet, collect(), '', null, $period, $setting);
            $this->configureRtFormPrintLayout($sheet, $lastRow);
        }
    }

    private function configureRtFormSheet(Worksheet $sheet): void
    {
        $sheet->setShowGridlines(false);
        $sheet->getParent()->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sheet->getParent()->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        foreach ([
            'A' => 6,
            'B' => 28,
            'C' => 20,
            'D' => 5,
            'E' => 15,
            'F' => 23,
            'G' => 17,
            'H' => 24,
            'I' => 38,
            'J' => 20,
            'K' => 28,
        ] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function configureRtFormPrintLayout(Worksheet $sheet, int $lastRow): void
    {
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->getPageMargins()
            ->setTop(0.5)
            ->setRight(0.35)
            ->setBottom(0.5)
            ->setLeft(0.35);
        $sheet->getHeaderFooter()->setOddFooter('Halaman &P dari &N');
        $sheet->getPageSetup()->setPrintArea('A1:K'.$lastRow);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(11, 11);
        $sheet->freezePane('C12');
    }

    private function writeRtFormReport(
        Worksheet $sheet,
        Collection $records,
        string $source,
        ?string $coordinator,
        string $periodHeading,
        \App\Models\SantunanRamadhanAgeSetting $setting,
    ): int {
        $this->writeRtFormHeader($sheet, $source, $coordinator, $periodHeading, $setting);
        $evaluated = $records->map(fn ($record) => [
            'record' => $record,
            'evaluation' => $this->ages->evaluate($record, $setting),
        ]);
        $eligibleCount = $evaluated->where('evaluation.status', SantunanAgeValidationService::ELIGIBLE)->count();
        $this->writeSectionRow($sheet, 8, 'BAGIAN A — DAFTAR PENERIMA ('.$eligibleCount.')', 'FFD1FAE5', 11, 'K');
        $first = $records->first();
        $region = $first && (filled($first->rt) || filled($first->rw))
            ? 'RT '.($first->rt ?: '-').' / RW '.($first->rw ?: '-')
            : 'RT/RW Belum Diisi';
        $this->writeSectionRow($sheet, 9, $region, 'FFD1FAE5', 10, 'K');
        $this->writeTotalRow($sheet, 10, $eligibleCount, 'K');
        $sheet->fromArray([
            'NO.', 'NAMA PENERIMA', 'KATEGORI', 'JK', 'TANGGAL LAHIR',
            'UMUR', 'TAHUN TERDAFTAR', 'STATUS VALIDASI USIA', 'ALAMAT', 'TTD', 'KETERANGAN',
        ], null, 'A11');
        $this->styleTableHeader($sheet, 11, 'K');
        $sheet->getRowDimension(11)->setRowHeight(32);
        if ($records->isEmpty()) {
            $this->writeEmptyMessage($sheet, 12, 'K');

            return 12;
        }

        $rank = [
            SantunanAgeValidationService::ELIGIBLE => 0,
            SantunanAgeValidationService::NEEDS_VERIFICATION => 1,
            SantunanAgeValidationService::OVER_LIMIT => 2,
        ];
        $evaluated = $evaluated->sort(function ($left, $right) use ($rank): int {
            $statusOrder = ($rank[$left['evaluation']['status']] ?? 1) <=> ($rank[$right['evaluation']['status']] ?? 1);
            $nameOrder = strnatcasecmp((string) $left['record']->nama_lengkap, (string) $right['record']->nama_lengkap);

            return $statusOrder ?: ($nameOrder ?: ((int) $left['record']->id <=> (int) $right['record']->id));
        })->values();
        $row = 12;
        foreach ($evaluated as $index => $item) {
            $record = $item['record'];
            $evaluation = $item['evaluation'];
            $sheet->setCellValue('A'.$row, $index + 1);
            $values = [
                'B' => $record->nama_lengkap ?: 'Belum diisi',
                'C' => self::SHEETS[$record->kategori] ?? $record->kategori,
                'D' => $record->jenis_kelamin ?: 'Belum diisi',
                'F' => $evaluation['age'] ?? $this->formatAge($record),
                'H' => $evaluation['status'] === SantunanAgeValidationService::OVER_LIMIT
                    ? 'MELEBIHI BATAS UMUR' : $evaluation['label'],
                'I' => $record->alamat ?: 'Belum diisi',
                'J' => '',
                'K' => '',
            ];
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit($column.$row, (string) $value, DataType::TYPE_STRING);
            }
            if ($record->tanggal_lahir) {
                $sheet->setCellValue('E'.$row, ExcelDate::PHPToExcel($record->tanggal_lahir));
                $sheet->getStyle('E'.$row)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
            } else {
                $sheet->setCellValue('E'.$row, 'Belum diisi');
            }
            $sheet->setCellValue('G'.$row, $record->tahun_terdaftar !== null ? (int) $record->tahun_terdaftar : '-');
            $this->styleTableBody($sheet, $row, $row, 'K');
            $sheet->getStyle('A'.$row.':K'.$row)->getBorders()->getAllBorders()->getColor()->setARGB('FF94A3B8');
            // Reserve writing space and grow wrapped rows for long names/addresses.
            $lines = 1;
            foreach ($values as $column => $value) {
                $capacity = max(1, (int) floor($sheet->getColumnDimension($column)->getWidth() * 0.85));
                $wrapped = 0;
                foreach (preg_split('/\R/u', (string) $value) as $line) {
                    $wrapped += max(1, (int) ceil(mb_strwidth($line) / $capacity));
                }
                $lines = max($lines, $wrapped);
            }
            $sheet->getRowDimension($row)->setRowHeight(min(409, max(42, $lines * 15 + 12)));
            if ($evaluation['status'] === SantunanAgeValidationService::OVER_LIMIT) {
                $sheet->getStyle('A'.$row.':K'.$row)->getFont()->setBold(true);
                $sheet->getStyle('A'.$row.':K'.$row)->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
            }
            $row++;
        }

        return $row - 1;
    }

    private function writeRtFormHeader(
        Worksheet $sheet,
        string $source,
        ?string $coordinator,
        string $periodHeading,
        \App\Models\SantunanRamadhanAgeSetting $setting,
    ): void {
        $this->writeMergedRow($sheet, 1, 'Data Peserta', 14, true, 'K');
        $this->writeMergedRow($sheet, 2, 'Santunan Anak Yatim dan Dhuafa', 14, true, 'K');
        $this->writeMergedRow($sheet, 3, 'Masjid Raudhatul Jannah', 12, true, 'K');
        $this->writeMergedRow($sheet, 4, $periodHeading, 10, false, 'K');
        $configurationNote = $setting->exists ? '' : ' (default sementara, belum tersimpan)';
        $this->writeMergedRow($sheet, 5, 'Tanggal acuan usia: '.$setting->tanggal_acuan->format('d/m/Y').$configurationNote, 10, false, 'K');
        $label = $source;
        if (filled($coordinator) && $coordinator !== $source) {
            $label .= ' — '.SantunanExportName::chairman($coordinator);
        }
        $this->writeMergedRow($sheet, 6, 'Sumber Informasi - '.$label, 11, true, 'K');
        $sheet->getStyle('A6:K6')->getAlignment()->setWrapText(true);
        $sheet->getRowDimension(6)->setRowHeight(32);
    }

    private function configureSheet(Worksheet $sheet): void
    {
        $sheet->setShowGridlines(false);
        $sheet->getParent()->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sheet->getParent()->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        foreach ([
            'A' => 7,
            'B' => 30,
            'C' => 24,
            'D' => 9,
            'E' => 17,
            'F' => 20,
            'G' => 17,
            'H' => 28,
            'I' => 18,
            'J' => 28,
            'K' => 28,
            'L' => 48,
        ] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function configurePrintLayout(Worksheet $sheet, int $lastRow): void
    {
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->getPageMargins()
            ->setTop(0.5)
            ->setRight(0.35)
            ->setBottom(0.5)
            ->setLeft(0.35);
        $sheet->getHeaderFooter()->setOddFooter('Halaman &P dari &N');
        $sheet->getPageSetup()->setPrintArea('A1:'.self::LAST_COLUMN.$lastRow);
    }

    private function writeReport(
        Worksheet $sheet,
        Collection $records,
        string $source,
        string $periodHeading,
        int &$couponNumber,
        \App\Models\SantunanRamadhanAgeSetting $setting,
    ): int {
        $this->writeSheetHeader($sheet, $source, $periodHeading, $setting);

        $this->writeMergedRow($sheet, 7, 'Legenda: baris merah muda = MELEBIHI BATAS UMUR', 9, true);
        $sheet->getStyle('A7:'.self::LAST_COLUMN.'7')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');

        if ($records->isEmpty()) {
            $this->writeEmptyMessage($sheet, 9);

            return 9;
        }

        [$overLimit, $mainRecords] = $records->partition(
            fn ($record) => $this->ages->evaluate($record, $setting)['status'] === SantunanAgeValidationService::OVER_LIMIT
        );
        $overLimit = $overLimit->values();
        $mainRecords = $mainRecords->values();
        $row = 9;

        if ($mainRecords->isNotEmpty()) {
            $this->writeSectionRow($sheet, $row++, 'BAGIAN A — DAFTAR PENERIMA ('.$mainRecords->count().')', 'FFD1FAE5', 11);
            $row = $this->writeRegionTables($sheet, $mainRecords, $row, $couponNumber, $setting);
        }

        if ($overLimit->isNotEmpty()) {
            if ($mainRecords->isNotEmpty()) {
                $row += 2;
            }
            $this->writeSectionRow($sheet, $row++, 'BAGIAN B — DAFTAR MELEBIHI BATAS UMUR ('.$overLimit->count().')', 'FFFECACA', 11);
            $row = $this->writeRegionTables($sheet, $overLimit, $row, $couponNumber, $setting);
        }

        return $row - 1;
    }

    private function writeSheetHeader(Worksheet $sheet, string $source, string $periodHeading, \App\Models\SantunanRamadhanAgeSetting $setting): void
    {
        $this->writeMergedRow($sheet, 1, 'Data Peserta', 14, true);
        $this->writeMergedRow($sheet, 2, 'Santunan Yatim Dhuafa', 14, true);
        $this->writeMergedRow($sheet, 3, masjid_name(), 11, true);
        $this->writeMergedRow($sheet, 4, $periodHeading, 10, false);
        $configurationNote = $setting->exists ? '' : ' (default sementara, belum tersimpan)';
        $this->writeMergedRow($sheet, 5, 'Tanggal acuan usia: '.$setting->tanggal_acuan->format('d/m/Y').$configurationNote, 9, false);
        $this->writeMergedRow($sheet, 6, 'Sumber Informasi - '.$source, 11, true);
    }

    private function writeRegionTables(
        Worksheet $sheet,
        Collection $records,
        int $row,
        int &$couponNumber,
        \App\Models\SantunanRamadhanAgeSetting $setting,
    ): int {
        $hasRegion = $records->contains(fn ($record) => filled($record->rt) || filled($record->rw));
        $groups = $hasRegion ? $this->sortedRegionGroups($records) : collect([$records]);

        foreach ($groups as $groupIndex => $groupRecords) {
            $first = $groupRecords->first();
            if ($hasRegion) {
                $heading = filled($first->rt) || filled($first->rw)
                    ? 'RT '.($first->rt ?: '-').' / RW '.($first->rw ?: '-')
                    : 'RT/RW Belum Diisi';
                $this->writeSectionRow($sheet, $row++, $heading, 'FFF2F2F2', 10);
            }
            $this->writeTotalRow($sheet, $row++, $groupRecords->count());

            $headerRow = $row++;
            $sheet->fromArray([
                'NO.',
                'NAMA PENERIMA',
                'KATEGORI',
                'JK',
                'TANGGAL LAHIR',
                'UMUR',
                'TAHUN TERDAFTAR',
                'STATUS VALIDASI USIA',
                'RT/RW',
                'KETUA RT',
                'SUMBER INFORMASI',
                'ALAMAT',
            ], null, 'A'.$headerRow);
            $this->styleTableHeader($sheet, $headerRow);

            $firstDataRow = $row;
            foreach ($this->sortedRecipients($groupRecords) as $localNumber => $record) {
                $couponNumber++;
                $sheet->setCellValue('A'.$row, $localNumber + 1);
                $sheet->setCellValue('B'.$row, $record->nama_lengkap ?: 'Belum diisi');
                $sheet->setCellValue('C'.$row, self::SHEETS[$record->kategori] ?? $record->kategori);
                $sheet->setCellValue('D'.$row, $record->jenis_kelamin ?: 'Belum diisi');

                if ($record->tanggal_lahir) {
                    $sheet->setCellValue('E'.$row, ExcelDate::PHPToExcel($record->tanggal_lahir));
                    $sheet->getStyle('E'.$row)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                } else {
                    $sheet->setCellValue('E'.$row, 'Belum diisi');
                }

                $evaluation = $this->ages->evaluate($record, $setting);
                $sheet->setCellValue('F'.$row, $evaluation['age'] ?? $this->formatAge($record));
                $statusLabel = $evaluation['status'] === SantunanAgeValidationService::OVER_LIMIT
                    ? 'MELEBIHI BATAS UMUR' : $evaluation['label'];
                $sheet->setCellValue('G'.$row, $record->tahun_terdaftar !== null ? (int) $record->tahun_terdaftar : '-');
                $sheet->setCellValue('H'.$row, $statusLabel);
                $sheet->setCellValue('I'.$row, filled($record->rt) || filled($record->rw) ? 'RT '.($record->rt ?: '-').' / RW '.($record->rw ?: '-') : '-');
                $sheet->setCellValue('J'.$row, SantunanExportName::chairman($record->nama_rt) ?: '-');
                $sheet->setCellValue('K'.$row, $record->sumber_informasi ?: '-');
                $sheet->setCellValue('L'.$row, $record->alamat ?: 'Belum diisi');
                if ($evaluation['status'] === SantunanAgeValidationService::OVER_LIMIT) {
                    $sheet->getStyle('A'.$row.':'.self::LAST_COLUMN.$row)
                        ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEE2E2');
                }
                $row++;
            }

            $this->styleTableBody($sheet, $firstDataRow, $row - 1);

            if ($groupIndex < $groups->count() - 1) {
                $row += 2;
            }
        }

        return $row;
    }

    private function periodHeading(Collection $records): string
    {
        $years = $records->pluck('tahun_program')->filter()->map(fn ($year) => (int) $year)->unique()->sort()->values();

        return $years
            ->map(fn (int $year) => "Ramadhan {$this->ramadanHijriYear($year)} H / {$year} M")
            ->implode(', ');
    }

    private function ramadanHijriYear(int $gregorianYear): int
    {
        $formatter = new IntlDateFormatter(
            'en_US@calendar=islamic',
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            config('app.timezone'),
            IntlDateFormatter::TRADITIONAL,
            'yyyy-M-d',
        );
        $date = CarbonImmutable::create($gregorianYear, 1, 1, 12, timezone: config('app.timezone'));

        while ($date->year === $gregorianYear) {
            [$hijriYear, $hijriMonth, $hijriDay] = array_map('intval', explode('-', $formatter->format($date->timestamp)));

            if ($hijriMonth === 9 && $hijriDay === 1) {
                return $hijriYear;
            }

            $date = $date->addDay();
        }

        throw new \RuntimeException("Tahun Ramadhan tidak ditemukan untuk {$gregorianYear}.");
    }

    private function regionHeading(?string $rt, ?string $rw, ?string $coordinator): string
    {
        $rtLabel = $this->displayGroupValue($rt);
        $rwLabel = $this->displayGroupValue($rw);
        $heading = "RT {$rtLabel} / RW {$rwLabel}";

        if (filled($coordinator)) {
            return $heading.' — '.SantunanExportName::chairman($coordinator);
        }

        return $rtLabel === 'Belum diisi' && $rwLabel === 'Belum diisi'
            ? $heading.' — Belum diisi'
            : $heading;
    }

    private function writeMergedRow(Worksheet $sheet, int $row, string $value, int $fontSize, bool $bold, string $lastColumn = self::LAST_COLUMN): void
    {
        $sheet->setCellValue('A'.$row, $value);
        $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
        $sheet->getStyle('A'.$row)->getFont()->setBold($bold)->setSize($fontSize);
        $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension($row)->setRowHeight($fontSize + 8);
    }

    private function writeSectionRow(Worksheet $sheet, int $row, string $value, string $fill, int $fontSize, string $lastColumn = self::LAST_COLUMN): void
    {
        $this->writeMergedRow($sheet, $row, $value, $fontSize, true, $lastColumn);
        $sheet->getStyle('A'.$row.':'.$lastColumn.$row)
            ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($fill);
        $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        $sheet->getStyle('A'.$row.':'.$lastColumn.$row)
            ->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFB7C9B9');
    }

    private function writeTotalRow(Worksheet $sheet, int $row, int $total, string $lastColumn = self::LAST_COLUMN): void
    {
        $sheet->setCellValue('A'.$row, 'Total Penerima: '.$total);
        $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
        $sheet->getStyle('A'.$row)->getFont()->setBold(true);
        $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    }

    private function writeEmptyMessage(Worksheet $sheet, int $row, string $lastColumn = self::LAST_COLUMN): void
    {
        $sheet->setCellValue('A'.$row, 'Belum ada data penerima.');
        $sheet->mergeCells('A'.$row.':'.$lastColumn.$row);
        $sheet->getStyle('A'.$row)->getFont()->setItalic(true)->getColor()->setARGB('FF666666');
        $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
    }

    private function styleTableHeader(Worksheet $sheet, int $row, string $lastColumn = self::LAST_COLUMN): void
    {
        $range = 'A'.$row.':'.$lastColumn.$row;
        $sheet->getStyle($range)->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF385723');
        $sheet->getStyle($range)->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setWrapText(true);
        $sheet->getStyle($range)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFFFFFFF');
        $sheet->getRowDimension($row)->setRowHeight(26);
    }

    private function styleTableBody(Worksheet $sheet, int $firstRow, int $lastRow, string $lastColumn = self::LAST_COLUMN): void
    {
        $range = 'A'.$firstRow.':'.$lastColumn.$lastRow;
        $sheet->getStyle($range)->getAlignment()->setWrapText(true);
        $sheet->getStyle($range)->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)->getColor()->setARGB('FFD9E2D9');
        $sheet->getStyle('A'.$firstRow.':A'.$lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('D'.$firstRow.':H'.$lastRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('A'.$firstRow.':B'.$lastRow)->getNumberFormat()->setFormatCode('0');

        for ($row = $firstRow; $row <= $lastRow; $row++) {
            $sheet->getRowDimension($row)->setRowHeight(32);
        }
    }

    private function sortedRegionGroups(Collection $records): Collection
    {
        return $records
            ->sort(function ($left, $right) {
                foreach (['rw', 'rt'] as $field) {
                    $comparison = $this->compareGroupValues($left->{$field}, $right->{$field});

                    if ($comparison !== 0) {
                        return $comparison;
                    }
                }

                return 0;
            })
            ->groupBy(fn ($record) => implode('|', [
                $this->groupKey($record->rt),
                $this->groupKey($record->rw),
            ]))
            ->values();
    }

    private function compareGroupValues(?string $left, ?string $right): int
    {
        if (blank($left) && blank($right)) {
            return 0;
        }

        if (blank($left)) {
            return 1;
        }

        if (blank($right)) {
            return -1;
        }

        return strnatcasecmp($left, $right);
    }

    private function sortedRecipients(Collection $records): Collection
    {
        return $records->sort(function ($left, $right): int {
            $nameComparison = strnatcasecmp((string) $left->nama_lengkap, (string) $right->nama_lengkap);

            return $nameComparison !== 0 ? $nameComparison : ((int) $left->id <=> (int) $right->id);
        })->values();
    }

    private function genderOrder(?string $gender): int
    {
        return match ($gender) {
            'L' => 1,
            'P' => 2,
            default => 3,
        };
    }

    private function groupKey(?string $value): string
    {
        return filled($value) ? $value : '__empty__';
    }

    private function displayGroupValue(?string $value): string
    {
        return filled($value) ? $value : 'Belum diisi';
    }

    private function formatAge(SantunanParticipation $record): string
    {
        if ($record->umur !== null && filled($record->umur_satuan)) {
            return $record->umur.' '.Str::title($record->umur_satuan);
        }

        return 'Belum diisi';
    }

    private function uniqueSheetName(string $source, array &$usedNames): string
    {
        $baseName = preg_replace('/[\\\\\/\?\*\[\]:]/u', '-', trim($source, " \t\n\r\0\x0B'"));
        $baseName = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $baseName);
        $baseName = trim((string) $baseName, " \t\n\r\0\x0B'");
        if (strcasecmp($baseName, 'History') === 0) {
            $baseName = 'History RT';
        }
        $baseName = $baseName !== '' ? $baseName : 'Sumber';
        $candidate = rtrim(mb_substr($baseName, 0, 31), "'");
        $sequence = 2;
        $normalizedUsedNames = array_map('mb_strtolower', $usedNames);

        while (in_array(mb_strtolower($candidate), $normalizedUsedNames, true)) {
            $suffix = " ({$sequence})";
            $candidate = mb_substr($baseName, 0, 31 - mb_strlen($suffix)).$suffix;
            $sequence++;
        }

        $usedNames[] = $candidate;

        return $candidate;
    }

    private function allSourcesFilename(Collection $records): string
    {
        $period = $records->pluck('tahun_program')->filter()->unique()->sort()->implode('-');
        $periodPart = $period !== '' ? '-'.$period : '';

        return "Santunan-Ramadhan{$periodPart}-Semua-Sumber.xlsx";
    }

    private function filename(string $source, Collection $records): string
    {
        $period = $records->pluck('tahun_program')->filter()->unique()->sort()->implode('-');
        $normalizedSource = preg_replace('/[\\\\\/\?\*\[\]:]+/u', ' ', $source);
        $sourceSlug = rtrim(mb_substr(Str::slug((string) $normalizedSource), 0, 100), '-');
        $sourceSlug = $sourceSlug !== '' ? $sourceSlug : 'sumber';
        $periodPart = $period !== '' ? '-'.$period : '';

        return "Santunan-Ramadhan{$periodPart}-{$sourceSlug}.xlsx";
    }
}
