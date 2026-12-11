<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Company extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'companies';

    protected $fillable = [
        'nit', 'nrc', 'nombre', 'nombreComercial', 'codActividad', 'descActividad',
        'telefono', 'correo', 'ambiente', 'direccion',
        'mh_user', 'mh_password', 'password_pri',
        'clasificacion', 'onboarding', 'envio_local', 'modo_servicios', 'modo_caja', 'modo_inventario', 'modo_cotizaciones',
    ];

    // Hacienda credentials never leave the server.
    protected $hidden = ['mh_user', 'mh_password', 'password_pri'];

    protected $appends = ['has_mh_user', 'has_mh_password', 'has_password_pri'];

    protected function casts(): array
    {
        return [
            'mh_user' => 'encrypted',
            'mh_password' => 'encrypted',
            'password_pri' => 'encrypted',
            'envio_local' => 'boolean',
            'modo_servicios' => 'boolean',
            'modo_caja' => 'boolean',
            'modo_inventario' => 'boolean',
            'modo_cotizaciones' => 'boolean',
        ];
    }

    /** Atomic yearly quote number: COT-{año}-{0001}. */
    public function nextCotizacion(int $anio): string
    {
        $doc = $this->getConnection()->getCollection($this->getTable())->findOneAndUpdate(
            ['_id' => new \MongoDB\BSON\ObjectId((string) $this->getKey())],
            ['$inc' => ["cotizaciones_correlativo.$anio" => 1]],
            ['returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );

        return sprintf('COT-%d-%04d', $anio, (int) $doc['cotizaciones_correlativo'][(string) $anio]);
    }

    /** Atomic idEnvio for events (invalidación…); separate from every DTE correlativo. */
    public function nextEventoId(): int
    {
        $doc = $this->getConnection()->getCollection($this->getTable())->findOneAndUpdate(
            ['_id' => new \MongoDB\BSON\ObjectId((string) $this->getKey())],
            ['$inc' => ['eventos_correlativo' => 1]],
            ['returnDocument' => \MongoDB\Operation\FindOneAndUpdate::RETURN_DOCUMENT_AFTER],
        );

        return (int) $doc['eventos_correlativo'];
    }

    /** Local (simulated) sending: only with the server flag on and ambiente 00. Never reaches Hacienda. */
    public function esLocal(): bool
    {
        return (bool) $this->envio_local && config('hacienda.local.enabled') && ($this->ambiente ?? '00') === '00';
    }

    /** Companies created before onboarding existed count as completed. */
    public function onboardingCompleted(): bool
    {
        return ($this->onboarding ?? 'completed') === 'completed';
    }

    /**
     * Human-readable list of what is still missing to sign and send DTEs.
     * Validation works without it; emission refuses until the list is empty.
     */
    public function faltantesEnvio(): array
    {
        $d = (array) ($this->direccion ?? []);
        $checks = [
            'NIT de la empresa' => filled($this->nit),
            'NRC' => filled($this->nrc),
            'Razón social / nombre' => filled($this->nombre),
            'Actividad económica' => filled($this->codActividad) && filled($this->descActividad),
            'Teléfono' => filled($this->telefono),
            'Correo' => filled($this->correo),
            'Dirección completa (departamento, municipio, distrito, complemento)' => filled($d['departamento'] ?? null) && filled($d['municipio'] ?? null) && filled($d['distrito'] ?? null) && filled($d['complemento'] ?? null),
            'Usuario API de Hacienda' => $this->has_mh_user,
            'Contraseña API de Hacienda' => $this->has_mh_password,
            'Contraseña de la llave privada (firmador)' => $this->has_password_pri,
            'Certificado de firma verificado' => ($this->certificado['estado'] ?? null) === 'verificado',
        ];

        if ($this->envio_local) { // simulator: no Hacienda credentials; the firmador is optional (simulated signature)
            unset($checks['Usuario API de Hacienda'], $checks['Contraseña API de Hacienda'],
                $checks['Contraseña de la llave privada (firmador)'], $checks['Certificado de firma verificado']);
            $checks['Modo local habilitado en este servidor (HACIENDA_LOCAL_ENABLED)'] = (bool) config('hacienda.local.enabled');
        }

        return array_keys(array_filter($checks, fn ($ok) => ! $ok));
    }

    public function getHasMhUserAttribute(): bool { return filled($this->attributes['mh_user'] ?? null); }
    public function getHasMhPasswordAttribute(): bool { return filled($this->attributes['mh_password'] ?? null); }
    public function getHasPasswordPriAttribute(): bool { return filled($this->attributes['password_pri'] ?? null); }
}
