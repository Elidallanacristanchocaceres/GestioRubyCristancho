<?php

namespace Tests\Feature;

use App\Models\Adelanto;
use App\Models\Cita;
use App\Models\Consumo;
use App\Models\Estilista;
use App\Models\Permiso;
use App\Models\Servicio;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Correcciones de la auditoría (AUDITORIA_Y_SEGUIMIENTO.md): permisos de
 * profesionales, borrados que no pierden historial, último administrador y
 * claves foráneas.
 */
class SeguridadTest extends TestCase
{
    use DatabaseTransactions;

    private function usuario(string $role): User
    {
        return User::create([
            'name' => 'Usuario '.$role,
            'cedula' => (string) random_int(1000000000, 9999999999),
            'email' => $role.'-'.uniqid().'@test.local',
            'password' => 'secreto123',
            'role' => $role,
        ]);
    }

    private function profesional(): Estilista
    {
        return Estilista::create([
            'nombre' => 'Profesional '.uniqid(),
            'fecha_contratacion' => '2026-01-01',
            'porcentaje' => '50',
            'activo' => true,
        ]);
    }

    private function servicio(): Servicio
    {
        return Servicio::create(['nombre' => 'Servicio '.uniqid(), 'precio' => '50000', 'activo' => true]);
    }

    private function venta(array $atributos): Consumo
    {
        return Consumo::create(array_merge([
            'fecha' => '2026-11-10',
            'descripcion' => 'Servicio de prueba',
            'precio_cobrado' => '50000',
            'estado' => Consumo::ESTADO_ACTIVO,
        ], $atributos));
    }

    public function test_empleado_consulta_profesionales_pero_no_cambia_su_porcentaje(): void
    {
        $p = $this->profesional();
        Sanctum::actingAs($this->usuario(User::ROLE_EMPLEADO));

        $this->getJson('/api/estilistas')->assertOk();
        $this->getJson("/api/estilistas/{$p->id}")->assertOk();
        $this->putJson("/api/estilistas/{$p->id}", ['nombre' => $p->nombre, 'porcentaje' => 90])->assertForbidden();
        $this->postJson('/api/estilistas', ['nombre' => 'Nueva'])->assertForbidden();
        $this->deleteJson("/api/estilistas/{$p->id}")->assertForbidden();
        $this->postJson("/api/estilistas/{$p->id}/agenda", ['agenda' => []])->assertForbidden();

        $this->assertSame('50.00', (string) $p->fresh()->porcentaje);
    }

    public function test_el_permiso_de_profesionales_se_puede_otorgar_al_empleado(): void
    {
        $p = $this->profesional();
        $id = DB::table('permisos')->where('clave', 'profesionales.operar')->value('id');
        DB::table('permiso_roles')->updateOrInsert(['permiso_id' => $id, 'role' => 'empleado'], ['permitido' => true]);
        Sanctum::actingAs($this->usuario(User::ROLE_EMPLEADO));

        $this->postJson("/api/estilistas/{$p->id}/agenda", [
            'agenda' => [['dia_semana' => 1, 'hora_inicio' => '08:00', 'hora_fin' => '17:00']],
        ])->assertOk();
    }

    public function test_me_devuelve_los_permisos_efectivos(): void
    {
        foreach (['citas.ver' => true, 'citas.operar' => false] as $clave => $permitido) {
            $id = Permiso::firstOrCreate(['clave' => $clave], ['nombre' => $clave, 'grupo' => 'Citas'])->id;
            DB::table('permiso_roles')->updateOrInsert(['permiso_id' => $id, 'role' => 'invitado'], ['permitido' => $permitido]);
        }

        Sanctum::actingAs($this->usuario(User::ROLE_INVITADO));
        $permisos = $this->getJson('/api/me')->assertOk()->json('user.permisos');

        $this->assertContains('citas.ver', $permisos);
        $this->assertNotContains('citas.operar', $permisos);
        $this->assertNotContains('profesionales.operar', $permisos);

        Sanctum::actingAs($this->usuario(User::ROLE_ADMIN));
        $this->assertContains('profesionales.operar', $this->getJson('/api/me')->json('user.permisos'));
    }

    public function test_servicio_con_ventas_se_desactiva_en_vez_de_borrarse(): void
    {
        Sanctum::actingAs($this->usuario(User::ROLE_ADMIN));
        $servicio = $this->servicio();
        $venta = $this->venta(['servicio_id' => $servicio->id]);

        $this->deleteJson("/api/servicios/{$servicio->id}")->assertOk();

        $this->assertFalse((bool) $servicio->fresh()->activo);
        $this->assertSame($servicio->id, $venta->fresh()->servicio_id);

        $sinUso = $this->servicio();
        $this->deleteJson("/api/servicios/{$sinUso->id}")->assertOk();
        $this->assertNull(Servicio::find($sinUso->id));
    }

    public function test_profesional_con_adelantos_o_ventas_se_desactiva(): void
    {
        Sanctum::actingAs($this->usuario(User::ROLE_ADMIN));

        $conAdelanto = $this->profesional();
        Adelanto::create(['estilista_id' => $conAdelanto->id, 'fecha' => '2026-11-10', 'monto' => '20000']);
        $this->deleteJson("/api/estilistas/{$conAdelanto->id}")->assertOk();
        $this->assertNotNull(Estilista::find($conAdelanto->id));
        $this->assertFalse((bool) $conAdelanto->fresh()->activo);

        $conVenta = $this->profesional();
        $this->venta(['estilista_id' => $conVenta->id]);
        $this->deleteJson("/api/estilistas/{$conVenta->id}")->assertOk();
        $this->assertNotNull(Estilista::find($conVenta->id));
    }

    public function test_no_se_puede_quitar_el_rol_al_ultimo_administrador(): void
    {
        User::where('role', User::ROLE_ADMIN)->update(['role' => User::ROLE_EMPLEADO]);
        $admin = $this->usuario(User::ROLE_ADMIN);
        Sanctum::actingAs($admin);

        $this->putJson("/api/usuarios/{$admin->id}", [
            'name' => $admin->name,
            'cedula' => $admin->cedula,
            'email' => $admin->email,
            'role' => User::ROLE_EMPLEADO,
        ])->assertStatus(422)->assertJsonValidationErrors('role');

        $this->assertTrue($admin->fresh()->esAdmin());
    }

    public function test_la_base_impide_borrar_un_servicio_con_citas(): void
    {
        $servicio = $this->servicio();
        Cita::create([
            'servicio_id' => $servicio->id,
            'fecha_hora' => '2026-11-10 10:00:00',
            'estado' => Cita::ESTADO_PENDIENTE,
        ]);

        // Aunque algo intentara un borrado definitivo, la clave foránea lo frena.
        $this->expectException(QueryException::class);
        DB::table('servicios')->where('id', $servicio->id)->delete();
    }
}
