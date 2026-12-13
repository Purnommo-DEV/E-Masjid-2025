<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SantunanSource extends Model
{
    protected $guarded = ['id'];
    protected $casts = ['is_active' => 'boolean'];

    protected static function booted(): void
    {
        static::deleting(fn () => throw new LogicException('Source tidak dihapus; gunakan status nonaktif untuk mempertahankan riwayat.'));
    }

    public function participations(): HasMany
    {
        return $this->hasMany(SantunanParticipation::class, 'source_id');
    }
}
