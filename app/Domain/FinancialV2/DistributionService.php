<?php

namespace App\Domain\FinancialV2;

use App\Models\FinancialV2\AccountingEntity;
use App\Models\FinancialV2\Counterparty;
use App\Models\FinancialV2\Distribution;
use App\Models\FinancialV2\Program;
use App\Models\FinancialV2\FundRealization;
use App\Models\FinancialV2\FinancialTransaction;
use App\Models\FinancialV2\Journal;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/** Operational beneficiary records only. No lifecycle/posting writer dependency. */
final class DistributionService
{
    public function __construct(
        private readonly AuditTrailService $audit,
        private readonly DistributionRealizationLinkService $realizationLinks,
    ) {}

    public function saveBeneficiary(string $entityId, array $input, ?string $id, ?int $actor): Counterparty
    {
        $data = Validator::make($input, [
            'display_name' => 'required|string|max:240', 'contact_reference' => 'nullable|string|max:500',
            'address' => 'nullable|string|max:2000', 'rt' => 'nullable|string|max:10', 'rw' => 'nullable|string|max:10',
            'rt_coordinator_name' => 'nullable|string|max:160', 'beneficiary_notes' => 'nullable|string|max:2000',
            'beneficiary_type' => 'nullable|in:YATIM,DHUAFA,YATIM_DHUAFA,BELUM_DITENTUKAN',
            'status' => 'required|in:active,inactive,archived',
        ])->validate();

        return DB::transaction(function () use ($entityId, $data, $id, $actor) {
            AccountingEntity::whereKey($entityId)->where('status', 'active')->firstOrFail();
            $person = $id ? Counterparty::forEntity($entityId)->where('party_type', 'beneficiary')->lockForUpdate()->findOrFail($id) : new Counterparty;
            $data['beneficiary_type'] ??= $person->beneficiary_type ?: 'BELUM_DITENTUKAN';
            $person->fill($data + ['accounting_entity_id' => $entityId, 'party_type' => 'beneficiary']);
            if (! $id) {
                $person->code = 'BEN-'.Str::upper(Str::random(20));
                $person->created_by_user_id = $actor;
            }
            $person->updated_by_user_id = $actor;
            $person->save();
            $this->record($entityId, 'beneficiary.saved', $person->id, $actor);

            return $person;
        });
    }

    /**
     * Delete only unused beneficiary identities. Referenced identities remain intact
     * so operational snapshots and all Financial V2 facts keep valid foreign keys.
     *
     * @param  array<int, string>  $ids
     * @return array{deleted: int, protected: int, blocked: array<int, array{id:string,name:string,references:array<string,int>}>}
     */
    public function deleteBeneficiaries(string $entityId, array $ids, ?int $actor): array
    {
        $ids = array_values(array_unique($ids));
        Validator::make(['beneficiary_ids' => $ids], [
            'beneficiary_ids' => 'required|array|min:1',
            'beneficiary_ids.*' => 'required|uuid|distinct',
        ])->validate();

        try {
            return DB::transaction(function () use ($entityId, $ids, $actor): array {
                AccountingEntity::whereKey($entityId)->where('status', 'active')->firstOrFail();
                $people = Counterparty::query()->whereIn('id', $ids)->lockForUpdate()->get();
                $validSelection = $people->count() === count($ids)
                    && $people->every(fn (Counterparty $person) => $person->accounting_entity_id === $entityId && $person->party_type === 'beneficiary');
                if (! $validSelection) {
                    throw ValidationException::withMessages(['beneficiary_ids' => 'Pilihan penerima tidak valid atau berasal dari entitas lain.']);
                }

                $result = ['deleted' => 0, 'protected' => 0, 'blocked' => []];
                foreach ($people as $person) {
                    $references = $this->beneficiaryReferenceCounts($person->id);
                    if ($references !== []) {
                        $result['protected']++;
                        $result['blocked'][] = ['id' => $person->id, 'name' => $person->display_name, 'references' => $references];

                        continue;
                    }
                    $before = Arr::only($person->getAttributes(), [
                        'accounting_entity_id', 'code', 'party_type', 'beneficiary_type', 'display_name',
                        'address', 'rt', 'rw', 'rt_coordinator_name', 'contact_reference', 'status',
                    ]);
                    $this->record($entityId, 'beneficiary.deleted', $person->id, $actor, ['deleted_record' => $before]);
                    $person->delete();
                    $result['deleted']++;
                }

                return $result;
            });
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'beneficiary_ids' => 'Penerima tidak dapat dihapus karena pemeriksaan relasi tidak dapat dipastikan. Data dipertahankan untuk menjaga riwayat dan audit keuangan.',
            ]);
        }
    }

    public function create(string $entityId, array $input, ?int $actor): Distribution
    {
        $data = Validator::make($input, [
            'program_id' => 'required|uuid', 'title' => 'required|string|max:200',
            'period_label' => 'required|string|max:100', 'starts_on' => 'required|date_format:Y-m-d',
            'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on', 'notes' => 'nullable|string|max:2000',
        ])->validate();

        return DB::transaction(function () use ($entityId, $data, $actor) {
            AccountingEntity::whereKey($entityId)->where('status', 'active')->firstOrFail();
            Program::forEntity($entityId)->where('status', 'active')->lockForUpdate()->findOrFail($data['program_id']);
            $overlap = Distribution::forEntity($entityId)->where('program_id', $data['program_id'])
                ->where('starts_on', '<=', $data['ends_on'])->where('ends_on', '>=', $data['starts_on'])->exists();
            $this->require(! $overlap, 'Periode program bertumpang tindih dengan penyaluran yang sudah ada.');
            $distribution = Distribution::create($data + ['accounting_entity_id' => $entityId, 'status' => 'draft', 'created_by_user_id' => $actor, 'updated_by_user_id' => $actor]);
            $this->record($entityId, 'distribution.created', $distribution->id, $actor);

            return $distribution;
        });
    }

    public function copyPrevious(string $entityId, array $input, ?int $actor): Distribution
    {
        return DB::transaction(function () use ($entityId, $input, $actor) {
            $copy = $this->create($entityId, $input, $actor);
            $previous = Distribution::forEntity($entityId)->where('program_id', $copy->program_id)
                ->where('ends_on', '<', $copy->starts_on->toDateString())->orderByDesc('ends_on')->lockForUpdate()->first();
            $this->require($previous !== null, 'Belum ada penyaluran periode sebelumnya.');
            $copy->update(['copied_from_id' => $previous->id]);
            foreach ($previous->items()->with('latestIdentityCorrection')->get() as $item) {
                $person = $item->effective_beneficiary_id
                    ? Counterparty::forEntity($entityId)->where('party_type', 'beneficiary')->findOrFail($item->effective_beneficiary_id)
                    : null;
                $copy->items()->create([
                    'beneficiary_id' => $person?->id,
                    'recipient_key' => $person ? 'master:'.$person->id : $item->effective_recipient_key,
                    'amount' => $item->amount,
                    'notes' => $item->notes,
                    'identity_snapshot' => $person ? $this->snapshot($person) : $item->effective_identity_snapshot,
                ]);
            }
            $this->record($entityId, 'distribution.copied', $copy->id, $actor, ['copied_from_id' => $previous->id]);

            return $copy;
        });
    }

    public function updatePeriodLabel(string $entityId, string $id, array $input, ?int $actor): Distribution
    {
        $data = Validator::make([
            'period_label' => trim((string) ($input['period_label'] ?? '')),
            'revision' => $input['revision'] ?? null,
        ], [
            'period_label' => 'required|string|max:100',
            'revision' => 'required|integer|min:0',
        ], [
            'period_label.required' => 'Label periode wajib diisi.',
            'period_label.max' => 'Label periode maksimal 100 karakter.',
            'revision.required' => 'Versi data tidak tersedia. Muat ulang halaman sebelum menyimpan.',
        ])->validate();

        return DB::transaction(function () use ($entityId, $id, $data, $actor): Distribution {
            AccountingEntity::whereKey($entityId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $distribution = Distribution::forEntity($entityId)->lockForUpdate()->findOrFail($id);
            $this->require((int) $data['revision'] === (int) $distribution->revision, 'Data telah berubah. Muat ulang sebelum menyimpan.');

            $before = [
                'period_label' => $distribution->period_label,
                'starts_on' => $distribution->starts_on->toDateString(),
                'ends_on' => $distribution->ends_on->toDateString(),
                'revision' => $distribution->revision,
            ];
            $distribution->update([
                'period_label' => trim($data['period_label']),
                'revision' => $distribution->revision + 1,
                'updated_by_user_id' => $actor,
            ]);
            $after = [
                'period_label' => $distribution->period_label,
                'starts_on' => $distribution->starts_on->toDateString(),
                'ends_on' => $distribution->ends_on->toDateString(),
                'revision' => $distribution->revision,
            ];
            $this->audit->record($entityId, 'distribution.period_label_updated', 'ziswaf_distribution', $distribution->id, (string) Str::uuid(), $actor, $before, $after);

            return $distribution->fresh();
        });
    }

    public function item(string $entityId, string $id, array $input, ?string $itemId, bool $remove, ?int $actor): Distribution
    {
        return DB::transaction(function () use ($entityId, $id, $input, $itemId, $remove, $actor) {
            $distribution = $this->editable($entityId, $id, $input['revision'] ?? null);
            $item = $itemId ? $distribution->items()->findOrFail($itemId) : null;
            if ($remove) {
                $this->require($item !== null, 'Penerima tidak ditemukan.');
                $item->delete();
            } elseif ($item && filter_var($input['replace_beneficiary'] ?? false, FILTER_VALIDATE_BOOL)) {
                $data = Validator::make($input, [
                    'beneficiary_id' => 'required|uuid',
                ], [
                    'beneficiary_id.required' => 'Penerima pengganti wajib dipilih.',
                    'beneficiary_id.uuid' => 'Penerima pengganti tidak valid.',
                ])->validate();
                $person = Counterparty::forEntity($entityId)
                    ->where('party_type', 'beneficiary')
                    ->where('status', 'active')
                    ->lockForUpdate()
                    ->findOrFail($data['beneficiary_id']);
                $recipientKey = 'master:'.$person->id;
                $duplicate = $distribution->items()
                    ->where('recipient_key', $recipientKey)
                    ->where('id', '<>', $item->id)
                    ->exists();
                $this->require(! $duplicate, 'Penerima pengganti sudah tercatat dalam penyaluran ini.');

                $before = [
                    'item_id' => $item->id,
                    'beneficiary_id' => $item->beneficiary_id,
                    'recipient_key' => $item->recipient_key,
                    'identity_snapshot' => $item->identity_snapshot,
                    'amount' => $item->amount,
                    'notes' => $item->notes,
                ];
                $item->update([
                    'beneficiary_id' => $person->id,
                    'recipient_key' => $recipientKey,
                    'identity_snapshot' => $this->snapshot($person),
                ]);
                $after = [
                    'item_id' => $item->id,
                    'beneficiary_id' => $item->beneficiary_id,
                    'recipient_key' => $item->recipient_key,
                    'identity_snapshot' => $item->identity_snapshot,
                    'amount' => $item->amount,
                    'notes' => $item->notes,
                ];
                $this->audit->record($entityId, 'distribution.beneficiary_replaced', 'ziswaf_distribution', $distribution->id, (string) Str::uuid(), $actor, $before, $after);
            } else {
                $data = Validator::make($input, [
                    'beneficiary_id' => 'nullable|uuid',
                    'display_name' => 'nullable|required_without:beneficiary_id|string|max:240',
                    'contact_reference' => 'nullable|string|max:500',
                    'address' => 'nullable|string|max:2000',
                    'rt' => 'nullable|string|max:10',
                    'rw' => 'nullable|string|max:10',
                    'rt_coordinator_name' => 'nullable|string|max:160',
                    'beneficiary_type' => 'nullable|in:YATIM,DHUAFA,YATIM_DHUAFA,BELUM_DITENTUKAN',
                    'amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
                    'notes' => 'nullable|string|max:2000',
                ])->validate();
                $person = filled($data['beneficiary_id'] ?? null)
                    ? Counterparty::forEntity($entityId)->where('party_type', 'beneficiary')->where('status', 'active')->lockForUpdate()->findOrFail($data['beneficiary_id'])
                    : null;
                $snapshot = $person
                    ? ($item && $item->beneficiary_id === $person->id ? $item->identity_snapshot : $this->snapshot($person))
                    : $this->snapshotFromInput($data);
                $recipientKey = $person ? 'master:'.$person->id : $this->snapshotRecipientKey($snapshot);
                $duplicate = $distribution->items()->where('recipient_key', $recipientKey)->when($item, fn ($q) => $q->where('id', '<>', $item->id))->exists();
                $this->require(! $duplicate, 'Penerima sudah ada dalam penyaluran ini.');
                $data['amount'] = DecimalAmount::normalize($data['amount']);
                $attributes = Arr::only($data, ['amount', 'notes']) + [
                    'beneficiary_id' => $person?->id,
                    'recipient_key' => $recipientKey,
                    'identity_snapshot' => $snapshot,
                ];
                $item ? $item->update($attributes) : $distribution->items()->create($attributes);
            }
            $distribution->update(['revision' => $distribution->revision + 1, 'updated_by_user_id' => $actor]);
            if (! ($item && filter_var($input['replace_beneficiary'] ?? false, FILTER_VALIDATE_BOOL))) {
                $this->record($entityId, $remove ? 'distribution.item_removed' : 'distribution.item_saved', $id, $actor);
            }

            return $distribution;
        });
    }

    public function addItemsToDraft(string $entityId, string $id, array $input, ?int $actor): Distribution
    {
        return DB::transaction(function () use ($entityId, $id, $input, $actor) {
            $distribution = $this->editable($entityId, $id, $input['revision'] ?? null);
            $data = Validator::make($input, [
                'items' => 'required|array|min:1|max:200',
                'items.*.beneficiary_id' => 'required|uuid|distinct',
                'items.*.amount' => ['required', 'regex:/^\d{1,16}(\.\d{1,2})?$/'],
                'items.*.notes' => 'nullable|string|max:2000',
            ])->validate();
            $rows = array_values($data['items']);
            $beneficiaryIds = collect($rows)->pluck('beneficiary_id')->values();
            $people = Counterparty::forEntity($entityId)
                ->where('party_type', 'beneficiary')
                ->where('status', 'active')
                ->whereIn('id', $beneficiaryIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $this->require($people->count() === $beneficiaryIds->count(), 'Pilihan penerima harus aktif dan berasal dari entitas yang sama.');
            $duplicate = $distribution->items()->whereIn('recipient_key', $beneficiaryIds->map(fn (string $id): string => 'master:'.$id))->exists();
            $this->require(! $duplicate, 'Salah satu penerima sudah ada dalam penyaluran ini.');

            foreach ($rows as $row) {
                $person = $people->get($row['beneficiary_id']);
                $distribution->items()->create([
                    'beneficiary_id' => $person->id,
                    'recipient_key' => 'master:'.$person->id,
                    'amount' => DecimalAmount::normalize($row['amount']),
                    'notes' => $row['notes'] ?? null,
                    'identity_snapshot' => $this->snapshot($person),
                ]);
            }

            $distribution->update(['revision' => $distribution->revision + 1, 'updated_by_user_id' => $actor]);
            $this->record($entityId, 'distribution.items_added', $id, $actor, ['count' => count($rows)]);

            return $distribution;
        });
    }

    /** Backward-compatible entry point; all deletions now retain operational history. */
    public function deleteDraft(string $entityId, string $id, ?int $actor): void
    {
        $this->deleteDistribution($entityId, $id, $actor);
    }

    public function deleteDistribution(string $entityId, string $id, ?int $actor): void
    {
        DB::transaction(function () use ($entityId, $id, $actor): void {
            AccountingEntity::whereKey($entityId)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $distribution = Distribution::forEntity($entityId)->lockForUpdate()->findOrFail($id);
            $replacementIds = DB::table('financial_v2_distribution_correction_lineages')
                ->where('original_distribution_id', $distribution->id)->lockForUpdate()->get();
            $this->require($replacementIds->every(fn ($row) => $row->accounting_entity_id === $entityId), 'Entity riwayat koreksi tidak sesuai.');
            $realizationIds = array_values(array_unique(array_filter([
                $distribution->realization_id, ...$replacementIds->pluck('original_realization_id')->all(), ...$replacementIds->pluck('replacement_realization_id')->all(),
            ])));
            if ($realizationIds === []) {
                $this->require($distribution->status === 'draft' && $distribution->finalized_at === null,
                    'Hanya draft tanpa transaksi finansial atau penyaluran yang telah direversal dapat dihapus.');
            }
            foreach ($realizationIds as $realizationId) {
                $realization = FundRealization::forEntity($entityId)->lockForUpdate()->findOrFail($realizationId);
                $transaction = FinancialTransaction::forEntity($entityId)->lockForUpdate()->findOrFail($realization->transaction_id);
                $this->require($transaction->status === 'reversed' && $realization->status === 'reversed',
                    'Transaksi finansial masih terkait. Data POSTED wajib melalui reversal terlebih dahulu; draft terkait transaksi tidak dapat dihapus.');
                $journals = Journal::forEntity($entityId)->where('transaction_id', $transaction->id)->where('journal_status', 'posted')->lockForUpdate()->get();
                $this->require($journals->isNotEmpty(), 'Jurnal asli tidak ditemukan; penghapusan ditolak.');
                foreach ($journals as $journal) {
                    $reversal = Journal::forEntity($entityId)->where('reversal_of_journal_id', $journal->id)
                        ->where('journal_status', 'posted')->lockForUpdate()->first();
                    $this->require($reversal !== null, 'Reversal belum memiliki jurnal posted yang sah.');
                    $reversalTransaction = FinancialTransaction::forEntity($entityId)->lockForUpdate()->findOrFail($reversal->transaction_id);
                    $this->require($reversalTransaction->status === 'posted', 'Transaksi reversal belum posted atau tidak lagi efektif.');
                }
            }
            $this->require(
                ! Distribution::query()->where('copied_from_id', $distribution->id)->exists() || $realizationIds !== [],
                'Penyaluran tidak dapat dihapus karena masih menjadi sumber salinan periode berikutnya.'
            );

            $items = $distribution->items()->lockForUpdate()->get();
            $before = Arr::only($distribution->getAttributes(), [
                'accounting_entity_id', 'program_id', 'realization_id', 'copied_from_id', 'title',
                'period_label', 'starts_on', 'ends_on', 'status', 'revision', 'finalized_at',
            ]) + [
                'recipient_count' => $items->count(),
                'operational_total' => DecimalAmount::sum($items->pluck('amount')),
            ];

            $this->audit->record(
                $entityId,
                'distribution.deleted',
                'ziswaf_distribution',
                $distribution->id,
                (string) Str::uuid(),
                $actor,
                $before,
                ['deleted' => true, 'deletion_mode' => 'soft', 'realization_ids' => $realizationIds, 'recipients_retained' => true],
            );
            DistributionDeletionGuard::withinDeletion(fn () => $distribution->delete());
        });
    }

    public function finalize(string $entityId, string $id, string $realizationId, int $revision, ?int $actor): Distribution
    {
        return $this->realizationLinks->link($entityId, $id, $realizationId, $revision, $actor);
    }

    private function editable(string $entityId, string $id, mixed $revision): Distribution
    {
        $distribution = Distribution::forEntity($entityId)->lockForUpdate()->findOrFail($id);
        $this->require($distribution->status === 'draft' && $distribution->realization_id === null, 'Penyaluran final atau terkait realisasi tidak dapat diedit.');
        $this->require(filter_var($revision, FILTER_VALIDATE_INT) !== false && $revision !== null && (int) $revision === (int) $distribution->revision, 'Data telah berubah. Muat ulang sebelum menyimpan.');

        return $distribution;
    }

    private function snapshot(Counterparty $person): array
    {
        return Arr::only($person->getAttributes(), [
            'display_name', 'address', 'rt', 'rw', 'rt_coordinator_name', 'contact_reference',
            'beneficiary_type', 'status',
        ]);
    }

    /** @param array<string, mixed> $data */
    private function snapshotFromInput(array $data): array
    {
        return [
            'display_name' => trim((string) $data['display_name']),
            'address' => filled($data['address'] ?? null) ? trim((string) $data['address']) : null,
            'rt' => filled($data['rt'] ?? null) ? trim((string) $data['rt']) : null,
            'rw' => filled($data['rw'] ?? null) ? trim((string) $data['rw']) : null,
            'rt_coordinator_name' => filled($data['rt_coordinator_name'] ?? null) ? trim((string) $data['rt_coordinator_name']) : null,
            'contact_reference' => filled($data['contact_reference'] ?? null) ? trim((string) $data['contact_reference']) : null,
            'beneficiary_type' => $data['beneficiary_type'] ?? 'BELUM_DITENTUKAN',
            'status' => 'operational_snapshot',
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function snapshotRecipientKey(array $snapshot): string
    {
        $identity = collect(['display_name', 'contact_reference', 'address', 'rt', 'rw', 'rt_coordinator_name'])
            ->map(fn (string $field): string => mb_strtolower(trim((string) ($snapshot[$field] ?? '')), 'UTF-8'))
            ->implode("\x1F");

        return 'snapshot:'.hash('sha256', $identity);
    }

    /** @return array<string, int> */
    private function beneficiaryReferenceCounts(string $id): array
    {
        $references = [];
        foreach ([
            ['financial_v2_distribution_items', 'beneficiary_id', 'Penyaluran'],
            ['financial_v2_transactions', 'counterparty_id', 'Transaksi'],
            ['financial_v2_transaction_splits', 'counterparty_id', 'Rincian transaksi'],
            ['financial_v2_journal_lines', 'counterparty_id', 'Jurnal'],
            ['financial_v2_posting_rule_lines', 'fixed_counterparty_id', 'Aturan pencatatan'],
        ] as [$table, $column, $label]) {
            $count = DB::table($table)->where($column, $id)->count();
            if ($count > 0) {
                $references[$label] = $count;
            }
        }

        return $references;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['distribution' => $message]);
        }
    }

    private function record(string $entityId, string $event, string $id, ?int $actor, ?array $after = null): void
    {
        $this->audit->record($entityId, $event, str_starts_with($event, 'beneficiary.') ? 'ziswaf_beneficiary' : 'ziswaf_distribution', $id, (string) Str::uuid(), $actor, null, $after);
    }
}
