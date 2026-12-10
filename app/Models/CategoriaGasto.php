<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CategoriaGasto extends Model
{
    public const AMBITO_SALON = 'salon';

    public const AMBITO_CASA = 'casa';

    public const TIPO_FIJO = 'fijo';

    public const TIPO_VARIABLE = 'variable';

    /**
     * Categorías del salón que pidió la clienta (2026-12-09), con su tipo.
     * El pago semanal de los profesionales también es gasto fijo, pero no se
     * registra aquí: lo calcula el cierre semanal (su parte de cada servicio).
     *
     * @var array<string, string>
     */
    public const CATEGORIAS_SALON = [
        'Servicios (luz, agua)' => self::TIPO_FIJO,
        'Arriendo (vivienda)' => self::TIPO_FIJO,
        'Nómina' => self::TIPO_FIJO,
        'Publicidad' => self::TIPO_VARIABLE,
        'Gastos del salón' => self::TIPO_VARIABLE,
        'Pelo (extensiones)' => self::TIPO_VARIABLE,
        'Mantenimiento del aire' => self::TIPO_VARIABLE,
        'Otros' => self::TIPO_VARIABLE,
    ];

    protected $table = 'categoria_gastos';

    protected $fillable = [
        'nombre',
        'ambito',
        'tipo',
        'activo',
    ];

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function gastos(): HasMany
    {
        return $this->hasMany(Gasto::class, 'categoria_gasto_id');
    }
}
