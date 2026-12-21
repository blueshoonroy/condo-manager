<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Reimbursement extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['receipt_base64'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'reimbursed_on' => 'date'];
    }

    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->is_admin ? $query : $query->where('household_id', $user->household_id ?? 0);
    }

    public function status(): string
    {
        return $this->reimbursed_on ? 'reimbursed' : 'pending';
    }
}
