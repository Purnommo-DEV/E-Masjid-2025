<?php

namespace App\Models\FinancialV2;

use App\Domain\FinancialV2\DistributionDeletionGuard;
use App\Domain\FinancialV2\DistributionPeriodWriteGuard;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Distribution extends FinancialV2Model
{
    use SoftDeletes;

    /** Canonical scoped source for SQL aggregates/joins, including future reports. */
    public static function operationalTable(string $alias = 'financial_v2_distributions'): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::query()->fromSub(static::query()->select('financial_v2_distributions.*')->toBase(), $alias);
    }

    public static function canManageArchive(?\App\Models\User $user): bool
    {
        return self::canEditPeriod($user);
    }

    public static function canEditPeriod(?\App\Models\User $user): bool
    {
        return $user !== null && ($user->hasRole('SuperAdmin') || $user->can('edit penyaluran ziswaf'));
    }

    protected $table = 'financial_v2_distributions';

    protected $casts = ['starts_on' => 'date', 'ends_on' => 'date', 'finalized_at' => 'datetime'];

    protected static function booted(): void
    {
        static::updating(function (self $model): void {
            if ($model->isDirty(['period_label', 'starts_on', 'ends_on'])) {
                DistributionPeriodWriteGuard::assertEdit();
            }
            if ($model->isDirty('deleted_at')) {
                DistributionDeletionGuard::assertDeletionWrite();
            }
            $stored = self::withTrashed()->findOrFail($model->id);
            if ($stored->status !== 'draft' || $stored->realization_id !== null) {
                $metadataFields = ['period_label', 'starts_on', 'ends_on', 'revision', 'updated_by_user_id', 'updated_at', 'deleted_at'];
                if (array_diff(array_keys($model->getDirty()), $metadataFields) !== []) {
                    throw new \DomainException('Finalized distribution financial and operational facts are immutable.');
                }
            }
        });
        static::deleting(function (self $model): void {
            DistributionDeletionGuard::assertDeletionWrite();
            if ($model->isForceDeleting()) {
                throw new \DomainException('Distribution history must never be physically deleted.');
            }
        });
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function realization(): BelongsTo
    {
        return $this->belongsTo(FundRealization::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(DistributionItem::class);
    }

    public function copiedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'copied_from_id');
    }

    public function correctionLineage(): HasOne
    {
        return $this->hasOne(DistributionCorrectionLineage::class, 'original_distribution_id');
    }
}
