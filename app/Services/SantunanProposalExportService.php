<?php

namespace App\Services;

use App\Support\SantunanExportName;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

class SantunanProposalExportService
{
    public function __construct(private readonly SantunanProposalService $proposals, private readonly SantunanAgeValidationService $ages) {}

    public function create(array $filters): Spreadsheet
    {
        $records = $this->proposals->query($filters)->orderBy('nama_lengkap')->orderBy('id')->get();
        if ($records->isEmpty()) { throw ValidationException::withMessages(['export' => 'Tidak ada usulan sesuai filter aktif.']); }
        $setting = $this->ages->settingForYear($filters['tahun']);
        $book = new Spreadsheet;
        $book->getProperties()->setCreator(config('app.name'))->setTitle('Data Usulan Peserta Santunan');
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $book->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet = $book->getActiveSheet()->setTitle('Data Usulan');
        $sheet->setShowGridlines(false);
        foreach (['DATA USULAN PESERTA SANTUNAN', 'Santunan Anak Yatim dan Dhuafa — Masjid Raudhatul Jannah',
            $setting->periode_ramadhan.' / '.$filters['tahun'].' M', 'Total Usulan: '.$records->count(),
            'Tanggal acuan usia: '.$setting->tanggal_acuan->format('d/m/Y').' | Batas kelayakan: '.SantunanAgeValidationService::LIMIT_LABEL] as $index => $text) {
            $row = $index + 1;
            $sheet->mergeCells("A{$row}:R{$row}")->setCellValueExplicit('A'.$row, $text, DataType::TYPE_STRING);
            $sheet->getStyle('A'.$row)->getFont()->setBold($row <= 2)->setSize($row <= 2 ? 13 : 10);
            $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getRowDimension($row)->setRowHeight(24);
        }
        $sheet->fromArray(['NO', 'NAMA ANAK', 'KATEGORI', 'JK', 'TGL LAHIR', 'UMUR', 'TAHUN PROGRAM', 'NAMA ORTU',
            'ALAMAT', 'RT/RW', 'KETUA RT', 'SUMBER INFORMASI', 'WHATSAPP', 'NAMA PENGUSUL', 'STATUS USIA', 'STATUS USULAN', 'CATATAN USULAN', 'ALASAN PENOLAKAN'], null, 'A7');
        foreach (['A'=>6,'B'=>30,'C'=>22,'D'=>5,'E'=>14,'F'=>26,'G'=>15,'H'=>26,'I'=>42,'J'=>16,'K'=>24,'L'=>26,'M'=>20,'N'=>25,'O'=>25,'P'=>23,'Q'=>36,'R'=>36] as $col=>$width) { $sheet->getColumnDimension($col)->setWidth($width); }
        $sheet->getStyle('A7:R7')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A7:R7')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('047857');
        $sheet->getRowDimension(7)->setRowHeight(32);
        $labels = ['pending'=>'Menunggu Persetujuan','approved'=>'Disetujui','rejected'=>'Ditolak'];
        foreach ($records as $index => $record) {
            $row = $index + 8;
            $evaluation = $this->ages->evaluate($record, $setting);
            $sheet->setCellValue('A'.$row, $index + 1)->setCellValue('G'.$row, $record->tahun_program);
            $values = ['B'=>$record->nama_lengkap,'C'=>$record->kategori === 'dhuafa' ? 'Dhuafa' : 'Yatim yang Dhuafa','D'=>$record->jenis_kelamin,
                'F'=>$evaluation['age'] ?? $record->umur.' '.$record->umur_satuan,'H'=>$record->nama_orang_tua,'I'=>$record->alamat,
                'J'=>'RT '.($record->rt ?: '-').' / RW '.($record->rw ?: '-'),'K'=>SantunanExportName::chairman($record->nama_rt) ?: '-',
                'L'=>$record->sumber_informasi,'M'=>$record->no_wa ?: '-','N'=>$record->nama_pengusul,'O'=>$evaluation['label'],
                'P'=>$labels[$record->status],'Q'=>$record->catatan_usulan ?: '-','R'=>$record->alasan_penolakan ?: '-'];
            foreach ($values as $col=>$value) { $sheet->setCellValueExplicit($col.$row, (string) $value, DataType::TYPE_STRING); }
            if ($record->tanggal_lahir) { $sheet->setCellValue('E'.$row, Date::PHPToExcel($record->tanggal_lahir)); $sheet->getStyle('E'.$row)->getNumberFormat()->setFormatCode('dd/mm/yyyy'); }
            else { $sheet->setCellValue('E'.$row, '-'); }
            $sheet->getStyle('P'.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(['pending'=>'FEF3C7','approved'=>'D1FAE5','rejected'=>'FEE2E2'][$record->status]);
            $lines = 1;
            foreach ($values as $col=>$value) { $lines = max($lines, (int) ceil(mb_strwidth((string) $value) / max(1, $sheet->getColumnDimension($col)->getWidth() * .8))); }
            $sheet->getRowDimension($row)->setRowHeight(min(409, max(32, $lines * 15 + 8)));
        }
        $last = $records->count() + 7;
        $sheet->getStyle('A7:R'.$last)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
        $sheet->setAutoFilter('A7:R'.$last)->freezePane('C8');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(0)->setPrintArea('A1:R'.$last)->setRowsToRepeatAtTopByStartAndEnd(7,7);
        $sheet->getPageMargins()->setTop(.4)->setBottom(.4)->setLeft(.3)->setRight(.3);
        $sheet->getHeaderFooter()->setOddFooter('Halaman &P dari &N');

        return $book;
    }
}
