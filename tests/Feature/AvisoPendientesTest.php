<?php

namespace Tests\Feature;

use App\Http\Controllers\Voyager\VoyagerAuthController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;
use Tests\TestCase;

/**
 * Aviso de tramites pendientes que se muestra una vez por inicio de sesion
 * (partials.modal-aviso-seguridad + ruta avisos.pendientes-visto).
 *
 * Corre contra SQLite en memoria con solo las columnas que usan
 * Persona::where('user_id') y Derivation::resumenPara(): nunca toca la base
 * MySQL del .env.
 */
class AvisoPendientesTest extends TestCase
{
    private const PEOPLE_ID = 4645;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.aviso_test' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
            'database.default' => 'aviso_test',
            // El middleware Loggin escribe cada peticion en storage/logs.
            'logging.channels.requests' => ['driver' => 'monolog', 'handler' => NullHandler::class],
        ]);
        DB::setDefaultConnection('aviso_test');

        Schema::create('personas', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('people_id')->nullable();
        });
        Schema::create('entradas', function (Blueprint $t) {
            $t->id();
            $t->integer('personeria')->default(0);
            $t->integer('estado_id')->default(1);
            $t->integer('urgent')->default(0);
            $t->softDeletes();
        });
        Schema::create('derivations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('entrada_id');
            $t->unsignedBigInteger('people_id_para');
            $t->integer('transferred')->default(0);
            $t->integer('via')->nullable();
            $t->string('ok')->default('NO');
            $t->softDeletes();
        });

        // Usuario en memoria: el guard no necesita la tabla users.
        $this->user = (new User)->forceFill([
            'id'    => 667,
            'name'  => 'sergio coca martinez',
            'email' => 'sergio@example.test',
        ]);

        DB::table('personas')->insert(['user_id' => 667, 'people_id' => self::PEOPLE_ID]);
    }

    /** Crea una derivacion hacia el funcionario de prueba. */
    private function derivacion(array $derivacion = [], array $entrada = []): void
    {
        $entradaId = DB::table('entradas')->insertGetId($entrada + ['personeria' => 0, 'estado_id' => 1, 'urgent' => 0]);

        DB::table('derivations')->insert($derivacion + [
            'entrada_id'     => $entradaId,
            'people_id_para' => self::PEOPLE_ID,
            'transferred'    => 0,
            'via'            => 0,
            'ok'             => 'NO',
        ]);
    }

    /** Hace que request()->routeIs() vea la ruta indicada, como en una peticion real. */
    private function estarEn(string $uri): void
    {
        $request = Request::create($uri, 'GET');
        $route   = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);

        $this->app->instance('request', $request);
    }

    /** Renderiza el partial junto con lo que empuja al stack de javascript. */
    private function renderAviso()
    {
        $this->actingAs($this->user);

        return $this->blade("@include('partials.modal-aviso-seguridad')\n@stack('javascript')");
    }

    // ---- Ruta avisos.pendientes-visto ------------------------------------

    public function test_marcar_visto_guarda_el_flag_en_sesion(): void
    {
        $this->actingAs($this->user)
            ->post(route('avisos.pendientes-visto'))
            ->assertNoContent();

        $this->assertTrue(session('aviso_seguridad_shown'));
    }

    public function test_marcar_visto_exige_sesion_iniciada(): void
    {
        $this->post(route('avisos.pendientes-visto'))
            ->assertRedirect();

        $this->assertNull(session('aviso_seguridad_shown'));
    }

    public function test_el_login_vuelve_a_habilitar_el_aviso(): void
    {
        $request = Request::create('/admin/login', 'POST');
        $request->setLaravelSession($this->app['session']->driver());
        $request->session()->put('aviso_seguridad_shown', true);
        $request->session()->put('pwd_suggest_shown', true);

        $authenticated = new \ReflectionMethod(VoyagerAuthController::class, 'authenticated');
        $authenticated->invoke(new VoyagerAuthController, $request, $this->user);

        $this->assertFalse($request->session()->has('aviso_seguridad_shown'));
        $this->assertFalse($request->session()->has('pwd_suggest_shown'));
    }

    // ---- Partial: cuando se muestra y con que numeros -------------------

    public function test_sin_pendientes_no_hay_modal_pero_se_da_por_visto(): void
    {
        $vista = $this->renderAviso();

        $vista->assertDontSee('modal-aviso-seguridad', false);
        $vista->assertSee(route('avisos.pendientes-visto'), false);
    }

    public function test_cuenta_solo_pendientes_vigentes_y_separa_urgentes(): void
    {
        $this->derivacion();                                   // pendiente
        $this->derivacion();                                   // pendiente
        $this->derivacion([], ['urgent' => 1]);                // urgente
        $this->derivacion(['ok' => 'SI']);                     // ya derivado
        $this->derivacion(['via' => 1]);                       // via: solo toma conocimiento
        $this->derivacion(['transferred' => 1]);               // transferido
        $this->derivacion([], ['estado_id' => 4]);             // entrada no vigente
        $this->derivacion([], ['personeria' => 1]);            // personeria
        $this->derivacion(['people_id_para' => 999]);          // de otro funcionario
        $this->derivacion(['deleted_at' => now()]);            // derivacion borrada

        $vista = $this->renderAviso();

        $vista->assertSee('<h2 style="margin:0; color:#3498DB;">2</h2>', false);
        $vista->assertSee('<h2 style="margin:0; color:#f01a1a;">1</h2>', false);
        $vista->assertSee('Hay 1 trámite marcado como urgente.');
        $vista->assertSee('¡Hola, Sergio Coca Martinez!');
    }

    public function test_sin_urgentes_usa_estilo_informativo(): void
    {
        $this->derivacion();

        $vista = $this->renderAviso();

        $vista->assertSee('modal modal-info fade', false);
        $vista->assertSee('btn btn-primary js-ir-bandeja', false);
        $vista->assertDontSee('Urgentes');
    }

    public function test_con_urgentes_usa_estilo_de_peligro(): void
    {
        $this->derivacion();
        $this->derivacion([], ['urgent' => 1]);

        $vista = $this->renderAviso();

        $vista->assertSee('modal modal-danger fade', false);
        $vista->assertSee('btn btn-danger js-ir-bandeja', false);
    }

    public function test_quien_solo_tiene_urgentes_tambien_ve_el_aviso(): void
    {
        $this->derivacion([], ['urgent' => 1]);

        $vista = $this->renderAviso();

        $vista->assertSee('id="modal-aviso-seguridad"', false);
        $vista->assertSee('<h2 style="margin:0; color:#3498DB;">0</h2>', false);
        $vista->assertSee('<h2 style="margin:0; color:#f01a1a;">1</h2>', false);
    }

    // ---- Partial: boton "Ir a mi bandeja" (bug del modal que no se cerraba)

    public function test_fuera_de_la_bandeja_ofrece_ir_a_la_bandeja(): void
    {
        $this->derivacion();
        $this->estarEn('/admin');

        $vista = $this->renderAviso();

        $vista->assertSee('href="' . route('bandeja.index') . '"', false);
        $vista->assertSee('<i class="voyager-mail"></i> Ir a mi bandeja', false);
        $vista->assertDontSee('Ver mis trámites');
    }

    public function test_en_la_bandeja_el_boton_solo_cierra_el_modal(): void
    {
        $this->derivacion();
        $this->estarEn('/admin/bandeja');

        $vista = $this->renderAviso();

        $vista->assertSee('Ver mis trámites');
        $vista->assertDontSee('<i class="voyager-mail"></i> Ir a mi bandeja', false);
        $vista->assertDontSee('href="' . route('bandeja.index') . '"', false);
    }

    public function test_ir_a_la_bandeja_cierra_el_modal_y_espera_el_post_antes_de_navegar(): void
    {
        $this->derivacion();

        $vista = $this->renderAviso();

        // El clic se intercepta, se oculta el modal y se navega recien cuando
        // el POST de "visto" respondio (salga bien o no).
        $vista->assertSeeInOrder([
            "\$aviso.on('click', '.js-ir-bandeja'",
            'e.preventDefault();',
            "\$aviso.modal('hide');",
            'marcarVisto().always(function () {',
            'window.location.href = destino;',
        ], false);

        // Un solo POST: el de shown.bs.modal y el del clic comparten la peticion.
        $vista->assertSee('if (!marcado) {', false);
        $vista->assertSee("\$aviso.one('shown.bs.modal', marcarVisto);", false);
    }
}
