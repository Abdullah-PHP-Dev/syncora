<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Subscription extends Model
{
	protected $fillable = [
		'user_id',
		'bundle_id',
		'billing_period',
		'bundle_name',
		'start_date',
		'end_date',
		'status',
		'is_active',
		'auto_renew',
		'renewal_cycle',
		'renewal_payment',
		'cancelled_at',
		'renewal_attempted_at',
		'renewal_failed_at',
	];

	protected $casts = [
		'start_date' => 'date',
		'end_date' => 'date',
		'is_active' => 'boolean',
		'auto_renew' => 'boolean',
		// Tap customer / card / payment-agreement references - never card numbers.
		'renewal_payment' => 'encrypted:array',
		'cancelled_at' => 'datetime',
		'renewal_attempted_at' => 'datetime',
		'renewal_failed_at' => 'datetime',
	];

	private static ?bool $supportsRenewal = null;

	/**
	 * The renewal columns arrived in 2026_11_30_140000. Until that migration has
	 * run, a payment must still be fulfilled - checked once per process.
	 */
	public static function supportsRenewal(): bool
	{
		return self::$supportsRenewal ??= \Illuminate\Support\Facades\Schema::hasColumn('subscriptions', 'auto_renew');
	}

	/** Tests that build their own subscriptions table reset the memo. */
	public static function forgetSchemaCache(): void
	{
		self::$supportsRenewal = null;
	}

	/** Will this plan be charged again automatically at its end date? */
	public function renewsAutomatically(): bool
	{
		return $this->auto_renew && ! $this->cancelled_at && ! empty($this->renewal_payment['card_id'] ?? null);
	}

	/*
	|--------------------------------------------------------------------------
	| RELATIONS
	|--------------------------------------------------------------------------
	*/
	public function user()
	{
		return $this->belongsTo(User::class);
	}

	public function cycles()
	{
		return $this->hasMany(SubscriptionCycle::class);
	}

	public function bundle()
	{
		return $this->belongsTo(Bundle::class);
	}

	public function getBillingPeriodLabelAttribute()
	{
		return match ($this->billing_period) {
			3 => 'Quarterly',
			6 => 'Half Year',
			12 => 'Yearly',
			default => 'Monthly',
		};
	}

}
