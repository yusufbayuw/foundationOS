<?php

namespace Modules\Finance\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\Concerns\BelongsToTenant;
use RuntimeException;

/**
 * @property int $tenant_id
 * @property int $journal_entry_id
 * @property int $chart_of_account_id
 * @property string|null $debit
 * @property string|null $credit
 */
class JournalEntryLine extends Model
{
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::creating(function (self $line): void {
            $line->assertDraftParent();
            $line->assertValidAmountsAndAccount();
        });

        static::updating(function (self $line): void {
            $stored = self::withoutTenantScope()->withTrashed()->findOrFail($line->getRawOriginal('id'));
            $stored->assertDraftParent();

            if ((int) $stored->tenant_id !== (int) $line->tenant_id) {
                throw new RuntimeException('Journal line tenant cannot be reassigned.');
            }

            $line->assertDraftParent();
            $line->assertValidAmountsAndAccount();
        });

        static::deleting(function (self $line): void {
            self::withoutTenantScope()->withTrashed()->findOrFail($line->getRawOriginal('id'))->assertDraftParent();
        });
    }

    private function assertDraftParent(): void
    {
        $journal = JournalEntry::withoutTenantScope()->find($this->journal_entry_id);

        if (! $journal || (int) $journal->tenant_id !== (int) $this->tenant_id || $journal->isLockedForMutation()) {
            throw new RuntimeException('Journal lines can only be changed in a draft journal of the same tenant.');
        }
    }

    private function assertValidAmountsAndAccount(): void
    {
        $debit = (float) $this->debit;
        $credit = (float) $this->credit;

        if (! is_finite($debit) || ! is_finite($credit) || $debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0)) {
            throw new RuntimeException('Journal line debit and credit must be non-negative and mutually exclusive.');
        }

        if (! ChartOfAccount::withoutTenantScope()->where('tenant_id', $this->tenant_id)->whereKey($this->chart_of_account_id)->exists()) {
            throw new RuntimeException('Journal line account must belong to the same tenant.');
        }
    }

    protected $fillable = [
        'tenant_id',
        'journal_entry_id',
        'chart_of_account_id',
        'description',
        'debit',
        'credit',
    ];

    protected function casts(): array
    {
        return [
            'debit' => 'decimal:2',
            'credit' => 'decimal:2',
        ];
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function chartOfAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class);
    }
}
