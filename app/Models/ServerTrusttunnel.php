<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServerTrusttunnel extends Model
{
    protected $table = 'v2_server_trusttunnel';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'group_id' => 'array',
        'route_id' => 'array',
        'tags' => 'array',
        'anti_dpi' => 'boolean',
        'has_ipv6' => 'boolean',
    ];

    /**
     * The TLS names other than the certificate's that subscribers present to
     * this endpoint: its own custom SNI, and what the nodes that lead to it
     * tell theirs.
     *
     * @return string[]
     */
    public function otherServerNames(): array
    {
        $names = [];
        $nodes = self::where('parent_id', $this->id)->orderBy('id')->get(['id', 'host', 'hostname', 'custom_sni']);
        foreach ($nodes->prepend($this) as $node) {
            $name = $node->custom_sni ?: ($node->hostname ?: $node->host);
            $names[strtolower($name)] = $name;
        }
        unset($names[strtolower($this->hostname ?: $this->host)]);
        return array_values($names);
    }
}
