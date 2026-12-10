<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Estilista extends Model
{
    use SoftDeletes;

    protected $table = 'estilistas';

    protected $fillable = [
        'nombre',
        'especialidad',
        'telefono',
        'fecha_contratacion',
        'salario_base',
        'porcentaje',
        'aplica_diezmo',
        'activo',
    ];

    /** Lo que recibe el profesional de cada servicio (cobro − costo de producto). */
    public const PORCENTAJE_DEFECTO = '50';

    protected function casts(): array
    {
        return [
            'fecha_contratacion' => 'date',
            'salario_base' => 'decimal:2',
            'porcentaje' => 'decimal:2',
            'aplica_diezmo' => 'boolean',
            'activo' => 'boolean',
            'telefono' => 'encrypted',
        ];
    }

    public function citas(): HasMany
    {
        return $this->hasMany(Cita::class, 'estilista_id');
    }

    public function consumos(): HasMany
    {
        return $this->hasMany(Consumo::class, 'estilista_id');
    }

    /**
     * Si el profesional ya tiene citas, ventas de servicio, adelantos o
     * ventas, se desactiva en vez de borrarlo: su liquidación y su historial
     * deben seguir mostrando su nombre.
     */
    public function tieneHistorial(): bool
    {
        return $this->citas()->withTrashed()->exists()
            || $this->consumos()->exists()
            || $this->adelantos()->withTrashed()->exists()
            || Venta::withTrashed()->where('estilista_id', $this->id)->exists()
            || ConsumoServicio::where('estilista_id', $this->id)->exists();
    }

    public function adelantos(): HasMany
    {
        return $this->hasMany(Adelanto::class, 'estilista_id');
    }

    public function agenda(): HasMany
    {
        return $this->hasMany(AgendaEstilista::class, 'estilista_id');
    }
}
