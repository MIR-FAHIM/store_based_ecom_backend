<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A merchant's permission for Claude to read their shop. */
class McpGrant extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['code_hash', 'access_hash', 'refresh_hash', 'previous_refresh_hash', 'password_fingerprint'];

    protected $casts = [
        'code_expires_at' => 'datetime',
        'code_used_at' => 'datetime',
        'access_expires_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'refreshed_at' => 'datetime',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
