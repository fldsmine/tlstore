<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sign-in.
 *
 * Append-only on purpose: sessions answer "is this member here?", logins answer
 * "how often, from where, and with which method". `method` is one of password,
 * register, two_factor, social:google/facebook/telegram or impersonation.
 */
class UserLoginEvent extends Model
{
    /** Method => label the console prints. */
    public const METHOD_LABELS = [
        'password' => 'Password',
        'register' => 'New account',
        'two_factor' => 'Password + 2FA',
        'social:google' => 'Google',
        'social:facebook' => 'Facebook',
        'social:telegram' => 'Telegram',
        'impersonation' => 'Admin impersonation',
    ];

    protected $fillable = [
        'user_id', 'platform', 'method', 'app_version', 'ip_address', 'user_agent',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function methodLabel(): string
    {
        return self::METHOD_LABELS[$this->method] ?? ucfirst(str_replace(['_', ':'], ' ', $this->method));
    }
}
