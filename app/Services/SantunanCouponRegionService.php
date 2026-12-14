<?php

namespace App\Services;

use Illuminate\Support\Collection;

class SantunanCouponRegionService
{
    /** Resolve only explicit region data; never persist inferred address values. */
    public function resolve($record): ?array
    {
        $rawRt = trim((string) $record->rt);
        $rawRw = trim((string) $record->rw);
        $rt = $this->number($rawRt);
        $rw = $this->number($rawRw);
        if (($rawRt !== '' && $rt === null) || ($rawRw !== '' && $rw === null)) {
            return null;
        }
        $fromAddress = false;
        if ($rt === null || $rw === null) {
            $address = str_replace("\u{00A0}", ' ', (string) $record->alamat);
            $pairs = [];
            foreach ([
                '/\bRT\s*[.:]?\s*(\d{1,3})(?!\d)\s*(?:\/\s*(?:RW\s*[.:]?\s*)?|RW\s*[.:]?\s*)(\d{1,3})(?!\d)\b/iu',
                '/\bRT\s*\/\s*RW\s*[.:]?\s*(\d{1,3})(?!\d)\s*\/\s*(\d{1,3})(?!\d)\b/iu',
            ] as $pattern) {
                preg_match_all($pattern, $address, $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $addressRt = $this->number($match[1]);
                    $addressRw = $this->number($match[2]);
                    if ($addressRt === null || $addressRw === null) { return null; }
                    $pairs[$addressRt.'/'.$addressRw] = [$addressRt, $addressRw];
                }
            }
            if (count($pairs) !== 1) { return null; }
            [$addressRt, $addressRw] = array_values($pairs)[0];
            if (($rt !== null && $rt !== $addressRt) || ($rw !== null && $rw !== $addressRw)) { return null; }
            $rt ??= $addressRt;
            $rw ??= $addressRw;
            $fromAddress = true;
        }

        return ['rt' => $rt, 'rw' => $rw, 'label' => 'RT '.$rt.' / RW '.$rw, 'from_address' => $fromAddress];
    }

    public function label($record): ?string { return $this->resolve($record)['label'] ?? null; }

    public function sortKey($record): string
    {
        $region = $this->resolve($record);

        return $region ? sprintf('%010d/%010d', (int) $region['rw'], (int) $region['rt']) : 'zz';
    }

    public function sorted(Collection $records, bool $groupRegions): Collection
    {
        return $records->sort(function ($a, $b) use ($groupRegions): int {
            $region = $groupRegions ? strnatcasecmp($this->sortKey($a), $this->sortKey($b)) : 0;

            return $region ?: (strnatcasecmp((string) $a->nama_lengkap, (string) $b->nama_lengkap) ?: ($a->id <=> $b->id));
        });
    }

    public function groups(Collection $records, bool $groupRegions): Collection
    {
        return $this->sorted($records, $groupRegions)->groupBy(
            fn ($record) => $groupRegions ? ($this->label($record) ?? '') : ''
        );
    }

    private function number(string $value): ?string
    {
        return preg_match('/^\d{1,5}$/D', $value) && (int) $value > 0
            ? str_pad((string) (int) $value, 2, '0', STR_PAD_LEFT) : null;
    }
}
