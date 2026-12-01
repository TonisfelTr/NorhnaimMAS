<?php

declare(strict_types=1);

namespace App\Models;

use App\Billing\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BalanceTopup extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = ['*'];
    protected $hidden = ['checkout_payload', 'checkout_url'];
    protected $casts = [
        'amount_minor' => 'integer', 'refunded_minor' => 'integer', 'is_test' => 'boolean',
        'checkout_payload' => 'array', 'credited_at' => 'datetime',
    ];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function organization(): BelongsTo { return $this->belongsTo(MedicalOrganization::class, 'medical_organization_id'); }

    public function label(): string
    {
        if ($this->status === 'succeeded' && $this->refunded_minor > 0) {
            return $this->refunded_minor === $this->amount_minor ? 'Возвращён' : 'Частичный возврат';
        }
        return match ($this->status) {
            'created' => 'Создание платежа', 'pending' => 'Ожидает оплаты',
            'waiting_for_capture' => 'Ожидает завершения', 'succeeded' => 'Зачислен',
            'canceled' => 'Отменён', default => 'Уточняется',
        };
    }

    public function amountLabel(): string { return Money::display($this->amount_minor).' ₽'; }
    public function isFinal(): bool { return in_array($this->status, ['succeeded','canceled'], true); }
}
