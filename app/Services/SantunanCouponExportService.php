<?php

namespace App\Services;

use App\Support\SantunanExportName;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class SantunanCouponExportService
{
    public function __construct(private readonly SantunanCouponService $coupons, private readonly SantunanAgeValidationService $ages, private readonly SantunanCouponRegionService $regions) {}

    public function create(int $year): Spreadsheet
    {
        [$config, $coupons, $records] = $this->coupons->active($year);
        $setting = $this->ages->settingForYear($year);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator(config('app.name'))->setTitle('Daftar Nomor Kupon Santunan')->setCustomProperty('santunan_year', $year);
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $book->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $used = []; $index = 0;
        foreach ($config['sources'] as $source) {
            $items = $coupons->where('source', $source['name']);
            if ($items->isEmpty()) { continue; }
            $sheet = $index++ === 0 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($this->sheetName($source['name'], $used));
            $sheet->setShowGridlines(false);
            $color = strtoupper(ltrim($source['color'], '#'));
            $sheet->getTabColor()->setRGB($color);
            $rgb = array_map('hexdec', str_split($color, 2));
            // WCAG relative luminance chooses readable black/white text.
            $linear = array_map(fn ($channel) => $channel / 255 <= .04045 ? $channel / 255 / 12.92 : (($channel / 255 + .055) / 1.055) ** 2.4, $rgb);
            $luminance = .2126 * $linear[0] + .7152 * $linear[1] + .0722 * $linear[2];
            $text = $luminance > .179 ? '000000' : 'FFFFFF';
            $light = implode('', array_map(fn ($channel) => sprintf('%02X', (int) round($channel + (255 - $channel) * .85)), $rgb));
            foreach (['A' => 12, 'B' => 6, 'C' => 30, 'D' => 5, 'E' => 14, 'F' => 24, 'G' => 17, 'H' => 26, 'I' => 44] as $column => $width) {
                $sheet->getColumnDimension($column)->setWidth($width);
            }
            $headings = ['DAFTAR NOMOR KUPON', 'Santunan Anak Yatim dan Dhuafa', 'Masjid Raudhatul Jannah',
                $setting->periode_ramadhan.' / '.$year.' M', 'Sumber Informasi — '.$source['name'],
                'Nomor Kupon: '.$this->coupons->ranges($items->pluck('number')), 'Total Penerima: '.$items->count()];
            foreach ($headings as $offset => $heading) {
                $row = $offset + 1;
                $sheet->mergeCells("A{$row}:I{$row}")->setCellValueExplicit('A'.$row, $heading, DataType::TYPE_STRING);
                $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle('A'.$row)->getFont()->setSize($row <= 3 ? 13 : 10)->setBold($row <= 3);
                $sheet->getRowDimension($row)->setRowHeight($row === 5 || $row === 6 ? 32 : 22);
            }
            $sheet->fromArray(['NO KUPON', 'NO', 'NAMA ANAK', 'JK', 'TGL LAHIR', 'UMUR', 'TAHUN TERDAFTAR', 'NAMA ORTU', 'ALAMAT'], null, 'A9');
            $sheet->getStyle('A9:I9')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
            $sheet->getStyle('A9:I9')->getFont()->setBold(true)->getColor()->setRGB($text);
            $sheet->getStyle('A9:I9')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension(9)->setRowHeight(30);
            $row = 10; $localNumber = 0; $sectionRows = [];
            foreach ($this->recipientGroups($items, $records, $source['is_rt']) as $region => $groupItems) {
                $localNumber = 0;
                if ($source['is_rt']) {
                    $sectionRows[] = $row;
                    $heading = $region !== '' ? $this->regionHeading($region, $groupItems, $records) : 'RT/RW Belum Diisi';
                    $sheet->mergeCells("A{$row}:I{$row}")->setCellValueExplicit('A'.$row, $heading, DataType::TYPE_STRING);
                    $sheet->getStyle("A{$row}:I{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($light);
                    $sheet->getStyle('A'.$row)->getFont()->setBold(true)->setSize(10);
                    $sheet->getRowDimension($row++)->setRowHeight(24);
                    $sheet->mergeCells("A{$row}:I{$row}")->setCellValueExplicit('A'.$row, 'Total Penerima: '.$groupItems->count().' Anak', DataType::TYPE_STRING);
                    $sheet->getStyle("A{$row}:I{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($light);
                    $sheet->getStyle('A'.$row)->getFont()->setSize(9);
                    $sheet->getRowDimension($row++)->setRowHeight(20);
                }
                foreach ($groupItems as $coupon) {
                    $record = $records->get($coupon->participation_id);
                    $sheet->setCellValue('A'.$row, (int) $coupon->number)->setCellValue('B'.$row, ++$localNumber);
                    $values = ['C' => $record->nama_lengkap, 'D' => $record->jenis_kelamin,
                        'F' => $this->ages->evaluate($record, $setting)['age'], 'H' => $record->nama_orang_tua, 'I' => $record->alamat];
                    $lines = 1;
                    foreach ($values as $column => $value) {
                        $sheet->setCellValueExplicit($column.$row, (string) $value, DataType::TYPE_STRING);
                        $capacity = max(1, (int) ($sheet->getColumnDimension($column)->getWidth() * .8));
                        $wrapped = 0;
                        foreach (preg_split('/\R/u', (string) $value) as $line) { $wrapped += max(1, (int) ceil(mb_strwidth($line) / $capacity)); }
                        $lines = max($lines, $wrapped);
                    }
                    $sheet->setCellValue('E'.$row, Date::PHPToExcel($record->tanggal_lahir));
                    $sheet->getStyle('E'.$row)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                    $sheet->setCellValue('G'.$row, $record->tahun_terdaftar !== null ? (int) $record->tahun_terdaftar : '-');
                    $sheet->getStyle('G'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    $sheet->getRowDimension($row)->setRowHeight(min(409, max(30, $lines * 15 + 8)));
                    $row++;
                }
            }
            $last = $row - 1;
            $sheet->getStyle('A9:I'.$last)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
            $sheet->getStyle('A10:B'.$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('D10:E'.$last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            foreach ($sectionRows as $sectionRow) {
                $sheet->getStyle('A'.$sectionRow.':I'.($sectionRow + 1))->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            }
            $sheet->freezePane('C10');
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
                ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0)->setPrintArea('A1:I'.$last)->setRowsToRepeatAtTopByStartAndEnd(9, 9);
            $sheet->getPageMargins()->setTop(.4)->setBottom(.4)->setLeft(.3)->setRight(.3);
            $sheet->getHeaderFooter()->setOddFooter('Halaman &P dari &N');
        }
        $book->setActiveSheetIndex(0);

        return $book;
    }

    private function recipientGroups(Collection $items, Collection $records, bool $groupRegions): Collection
    {
        $byParticipant = $items->keyBy('participation_id');
        return $this->regions->groups($items->map(fn ($coupon) => $records->get($coupon->participation_id)), $groupRegions)
            ->map(fn ($group) => $group->map(fn ($record) => $byParticipant->get($record->id)));
    }

    private function regionHeading(string $region, Collection $items, Collection $records): string
    {
        $coordinator = $items
            ->map(fn ($coupon) => $records->get($coupon->participation_id))
            // Resolve the coordinator from the participations in this exported RT/RW group.
            ->filter(fn ($record) => $record && filled($record->nama_rt) && $this->regions->label($record) === $region)
            ->map(fn ($record) => trim($record->nama_rt))
            ->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->first();

        return filled($coordinator) ? $region.' - ('.SantunanExportName::chairman($coordinator).')' : $region;
    }

    private function sheetName(string $name, array &$used): string
    {
        $base = trim((string) preg_replace('/[\\x00-\\x1F\\x7F\\\\\\/\?\*\[\]:]/u', '-', $name), " '\t\n\r");
        $base = $base === '' ? 'Sumber' : (strcasecmp($base, 'History') === 0 ? 'History Sumber' : $base);
        $candidate = rtrim(mb_substr($base, 0, 31), "'"); $index = 2;
        while (in_array(mb_strtolower($candidate), $used, true)) {
            $suffix = ' ('.$index++.')';
            $candidate = rtrim(mb_substr($base, 0, 31 - mb_strlen($suffix)), "'").$suffix;
        }
        $used[] = mb_strtolower($candidate);

        return $candidate;
    }
}
