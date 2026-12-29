<?php

namespace Tests\Feature;

use App\Models\CadenaCiclo;
use App\Models\Elongacion;
use App\Models\Linea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ElongacionCycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_automatic_whatsapp_runs_after_the_record_transaction_has_committed(): void
    {
        config(['services.ultramsg.instance' => 'fixture', 'services.ultramsg.token' => 'fixture', 'services.ultramsg.url' => 'https://fixture.invalid']);
        $levels = [];
        \Illuminate\Support\Facades\Http::fake(function () use (&$levels) {
            $levels[] = \Illuminate\Support\Facades\DB::transactionLevel();
            return \Illuminate\Support\Facades\Http::response(['sent' => true]);
        });
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-04');
        $this->crearCiclo('L-04', 1, 'Transaction fixture', ['linea_id' => $linea->id]);
        $payload = $this->payloadBase();
        for ($i = 1; $i <= 10; $i++) $payload['bombas_' . $i] = $payload['vapor_' . $i] = 175.6;
        $initialLevel = \Illuminate\Support\Facades\DB::transactionLevel();
        $this->postElongacion($user, $payload)->assertRedirect(route('elongaciones.index', ['linea' => 'L-04']));
        $this->assertSame([$initialLevel], $levels, 'No provider request may hold the record transaction open.');
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        $this->assertDatabaseCount('elongaciones', 1);
    }

    public function test_rolled_back_record_does_not_send_automatic_whatsapp(): void
    {
        config(['services.ultramsg.instance' => 'fixture', 'services.ultramsg.token' => 'fixture', 'services.ultramsg.url' => 'https://fixture.invalid']);
        \Illuminate\Support\Facades\Http::fake();
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-04');
        $this->crearCiclo('L-04', 1, 'Rollback fixture', ['linea_id' => $linea->id]);
        $payload = $this->payloadBase();
        for ($i = 1; $i <= 10; $i++) $payload['bombas_' . $i] = $payload['vapor_' . $i] = 175.6;
        try {
            \Illuminate\Support\Facades\DB::transaction(function () use ($user, $payload) {
                $this->postElongacion($user, $payload)->assertRedirect(route('elongaciones.index', ['linea' => 'L-04']));
                throw new \RuntimeException('fixture rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('fixture rollback', $exception->getMessage());
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->assertDatabaseCount('elongaciones', 0);
    }

    public function test_index_without_filters_shows_only_latest_record_per_line(): void
    {
        $this->crearLinea('L-04');
        $this->crearLinea('L-05');

        $cicloL04 = $this->crearCiclo('L-04', 1, 'Proveedor A');
        $cicloL05 = $this->crearCiclo('L-05', 1, 'Proveedor B');

        $primeroL04 = $this->crearElongacion($cicloL04, [
            'linea' => 'L-04',
            'hodometro' => 100,
            'bombas_promedio' => 173.25,
            'vapor_promedio' => 174.50,
            'created_at' => now()->subDays(2),
        ]);
        $ultimoL04 = $this->crearElongacion($cicloL04, [
            'linea' => 'L-04',
            'hodometro' => 200,
            'proveedor' => 'Proveedor de la medición',
            'bombas_promedio' => 174.00,
            'bombas_porcentaje' => 0.58,
            'vapor_promedio' => 173.50,
            'vapor_porcentaje' => 0.29,
            'created_at' => now()->subDay(),
        ]);
        $ultimoL05 = $this->crearElongacion($cicloL05, [
            'linea' => 'L-05',
            'hodometro' => 300,
            'proveedor' => null,
            'created_at' => now(),
        ]);

        $response = $this->actingAs(User::factory()->withRole(User::ROLE_TECNICO)->create())
            ->get(route('elongaciones.index'));

        $response->assertOk()
            ->assertViewHas('totalRegistros', 2)
            ->assertDontSee('<table class="elongaciones-table">', false)
            ->assertSee('id="elongaciones-history-dialog"', false);

        $registrosPorLinea = $response->viewData('registrosPorLinea');
        $this->assertEquals([$ultimoL04->id, $primeroL04->id], $registrosPorLinea['L-04']->modelKeys());
        $this->assertSame($ultimoL05->id, $registrosPorLinea['L-05']->first()->id);
        $response->assertSee('images/icono-maquina-cover.png')->assertSeeInOrder([
            'Bombas', '0.58%', 'Base', '1.00 mm', 'Rev.', '+0.75 mm',
            'Vapor', '0.29%', 'Base', '0.50 mm', 'Rev.', '-1.00 mm',
            'Hodómetro actual', '2:00 h', 'Proveedor de la medición', 'Última medición',
            'Hodómetro actual', '3:00 h', 'Proveedor B', 'Última medición',
        ]);
    }

    public function test_index_date_range_applies_to_the_history_and_caps_the_trend_per_line(): void
    {
        $linea = $this->crearLinea('L-04');
        $ciclo = $this->crearCiclo('L-04', 1, 'Proveedor A', ['linea_id' => $linea->id]);
        $this->crearElongacion($ciclo, ['created_at' => '2026-10-24 23:59:59']);
        $primera = $this->crearElongacion($ciclo, ['created_at' => '2026-10-25 00:00:00']);
        for ($hora = 1; $hora <= 11; $hora++) {
            $this->crearElongacion($ciclo, ['created_at' => sprintf('2026-10-25 %02d:00:00', $hora)]);
        }
        $ultima = $this->crearElongacion($ciclo, ['created_at' => '2026-10-25 23:59:59']);
        $this->crearElongacion($ciclo, ['created_at' => '2026-10-26 00:00:00']);

        $response = $this->actingAs(User::factory()->withRole(User::ROLE_TECNICO)->create())
            ->get(route('elongaciones.index', ['fecha_desde' => '2026-10-25', 'fecha_hasta' => '2026-10-25']));

        $response->assertOk()->assertViewHas('totalRegistros', 13);
        $tendencia = $response->viewData('registrosPorLinea')['L-04'];
        $this->assertCount(12, $tendencia);
        $this->assertSame($ultima->id, $tendencia->first()->id);
        $this->assertNotContains($primera->id, $tendencia->modelKeys());
    }

    public function test_machine_card_history_paginates_only_measurements_for_its_line_and_filters(): void
    {
        $linea = $this->crearLinea('L-04');
        $otraLinea = $this->crearLinea('L-05');
        $ciclo = $this->crearCiclo('L-04', 1, 'Proveedor A', ['linea_id' => $linea->id]);
        $otroCiclo = $this->crearCiclo('L-05', 1, 'Proveedor A', ['linea_id' => $otraLinea->id]);
        $this->crearElongacion($otroCiclo, ['created_at' => '2026-10-25 12:00:00']);
        $this->crearElongacion($ciclo, ['created_at' => '2026-10-26 12:00:00']);
        $primera = $this->crearElongacion($ciclo, ['created_at' => '2026-10-25 00:00:00']);
        for ($hora = 1; $hora <= 15; $hora++) {
            $this->crearElongacion($ciclo, ['created_at' => sprintf('2026-10-25 %02d:00:00', $hora)]);
        }

        $this->actingAs(User::factory()->withRole(User::ROLE_TECNICO)->create());
        $filtros = ['linea' => 'L-04', 'fecha_hasta' => '2026-10-25', 'proveedor' => 'Proveedor A'];
        $headers = ['X-Elongaciones-Historial' => '1'];

        $primeraPagina = $this->get(route('elongaciones.index', $filtros), $headers)
            ->assertOk()
            ->assertHeader('X-Elongaciones-Historial', '1')
            ->assertViewIs('elongaciones.partials.historial');
        $historial = $primeraPagina->viewData('elongaciones');
        $this->assertSame(16, $historial->total());
        $this->assertSame(['L-04'], $historial->getCollection()->pluck('linea')->unique()->values()->all());

        $this->get($historial->nextPageUrl(), $headers)
            ->assertOk()
            ->assertViewHas('elongaciones', fn ($pagina) => $pagina->total() === 16
                && $pagina->getCollection()->modelKeys() === [$primera->id]);

        $this->get($historial->nextPageUrl())
            ->assertOk()
            ->assertSeeText('Historial de mediciones de L-04')
            ->assertSee('<table class="elongaciones-table">', false)
            ->assertDontSee('id="elongaciones-history-dialog"', false)
            ->assertViewHas('elongaciones', fn ($pagina) => $pagina->getCollection()->modelKeys() === [$primera->id]);
    }

    public function test_index_highlights_only_the_latest_visible_record_when_revision_is_close_to_due(): void
    {
        $this->travelTo(now()->setDate(2026, 7, 6)->setTime(9, 0));

        $linea = $this->crearLinea('L-04');
        $ciclo = $this->crearCiclo('L-04', 1, 'Proveedor A', [
            'linea_id' => $linea->id,
        ]);

        $registroAnterior = $this->crearElongacion($ciclo, [
            'created_at' => '2026-05-01 18:00:00',
            'updated_at' => '2026-05-01 18:00:00',
        ]);
        $registroVigente = $this->crearElongacion($ciclo, [
            'created_at' => '2026-05-09 18:00:00',
            'updated_at' => '2026-05-09 18:00:00',
        ]);

        $response = $this->actingAs(User::factory()->withRole(User::ROLE_TECNICO)->create())
            ->get(route('elongaciones.index', ['linea' => 'L-04']));

        $response->assertOk();
        $response->assertViewHas('latestAlertableRecordIds', function (array $ids) use ($registroAnterior, $registroVigente): bool {
            return in_array($registroVigente->id, $ids, true)
                && !in_array($registroAnterior->id, $ids, true);
        });

        $html = $response->getContent();

        $this->assertSame(1, substr_count($html, 'data-elongacion-alert="upcoming"'));
        $this->assertSame(0, substr_count($html, 'data-elongacion-alert="overdue"'));
        $this->assertStringContainsString('Se necesita nuevo registro de elongaci&oacute;n', $html);
    }

    public function test_index_highlights_latest_visible_record_as_overdue_when_two_months_have_passed(): void
    {
        $this->travelTo(now()->setDate(2026, 7, 6)->setTime(9, 0));

        $linea = $this->crearLinea('L-05');
        $ciclo = $this->crearCiclo('L-05', 1, 'Proveedor B', [
            'linea_id' => $linea->id,
        ]);

        $this->crearElongacion($ciclo, [
            'created_at' => '2026-05-01 18:00:00',
            'updated_at' => '2026-05-01 18:00:00',
        ]);

        $response = $this->actingAs(User::factory()->withRole(User::ROLE_TECNICO)->create())
            ->get(route('elongaciones.index', ['linea' => 'L-05']));

        $panel = $response->assertOk()->getContent();
        $historial = $this->get(route('elongaciones.index', ['linea' => 'L-05', 'historial' => 1]), ['X-Elongaciones-Historial' => '1'])
            ->assertOk()
            ->getContent();

        $this->assertSame(1, substr_count($panel, 'data-elongacion-alert="overdue"'));
        $this->assertStringContainsString('Vencida por 5 dias', $panel);
        $this->assertSame(1, substr_count($historial, 'data-elongacion-alert="overdue"'));
        $this->assertStringContainsString('Vencida por 5 dias', $historial);
    }

    public function test_index_does_not_show_revision_alerts_for_closed_cycles_after_new_cycle_is_active(): void
    {
        $this->travelTo(now()->setDate(2026, 7, 6)->setTime(9, 0));

        $linea = $this->crearLinea('L-04');
        $cicloCerrado = $this->crearCiclo('L-04', 1, 'Proveedor anterior', [
            'linea_id' => $linea->id,
            'activa' => false,
            'retirada_en' => '2026-06-01 08:00:00',
        ]);
        $cicloActivo = $this->crearCiclo('L-04', 2, 'Proveedor actual', [
            'linea_id' => $linea->id,
            'activa' => true,
        ]);

        $registroHistorico = $this->crearElongacion($cicloCerrado, [
            'created_at' => '2026-05-01 18:00:00',
            'updated_at' => '2026-05-01 18:00:00',
        ]);
        $registroActivo = $this->crearElongacion($cicloActivo, [
            'created_at' => '2026-06-25 18:00:00',
            'updated_at' => '2026-06-25 18:00:00',
        ]);

        $response = $this->actingAs(User::factory()->withRole(User::ROLE_TECNICO)->create())
            ->get(route('elongaciones.index', ['linea' => 'L-04']));

        $response->assertOk();
        $response->assertViewHas('latestAlertableRecordIds', function (array $ids) use ($registroHistorico, $registroActivo): bool {
            return in_array($registroActivo->id, $ids, true)
                && !in_array($registroHistorico->id, $ids, true);
        });

        $html = $response->getContent();

        $this->assertSame(0, substr_count($html, 'data-elongacion-alert="upcoming"'));
        $this->assertSame(0, substr_count($html, 'data-elongacion-alert="overdue"'));
        $this->assertFalse($registroHistorico->fresh(['cadenaCiclo'])->revision_needs_alert);
    }

    public function test_store_creates_new_cycle_and_closes_previous_active_cycle(): void
    {
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-04');
        $cicloActivo = $this->crearCiclo('L-04', 1, 'Proveedor anterior', [
            'linea_id' => $linea->id,
            'hodometro_inicial' => 500,
            'instalada_en' => now()->subDays(10),
        ]);
        $cicloActivoDuplicado = $this->crearCiclo('L-04', 2, 'Proveedor duplicado', [
            'linea_id' => $linea->id,
            'hodometro_inicial' => 900,
            'instalada_en' => now()->subDays(3),
        ]);

        $response = $this->postElongacion($user, $this->payloadBase('L-04', [
            'linea' => 'L-04',
            'nueva_cadena' => 1,
            'proveedor' => 'Proveedor nuevo',
            'hodometro_inicial' => 1200,
            'hodometro' => 1200,
            'fecha_instalacion' => now()->toDateString(),
        ]));

        $response->assertRedirect(route('elongaciones.index', ['linea' => 'L-04']));

        $this->assertDatabaseHas('cadena_ciclos', [
            'linea' => 'L-04',
            'numero_ciclo' => 3,
            'proveedor' => 'Proveedor nuevo',
            'activa' => 1,
        ]);

        $this->assertDatabaseHas('cadena_ciclos', [
            'id' => $cicloActivo->id,
            'activa' => 0,
        ]);

        $this->assertDatabaseHas('cadena_ciclos', [
            'id' => $cicloActivoDuplicado->id,
            'activa' => 0,
        ]);

        $this->assertSame(1, CadenaCiclo::where('linea', 'L-04')->where('activa', true)->count());

        $nuevoCiclo = CadenaCiclo::where('linea', 'L-04')->where('numero_ciclo', 3)->firstOrFail();
        $elongacion = Elongacion::latest('id')->firstOrFail();

        $this->assertSame($nuevoCiclo->id, $elongacion->cadena_ciclo_id);
        $this->assertSame('Proveedor nuevo', $elongacion->proveedor);
        $this->assertSame(0, $elongacion->hodometro_ciclo);
    }

    public function test_store_without_new_cycle_uses_active_cycle(): void
    {
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-05');
        $cicloActivo = $this->crearCiclo('L-05', 1, 'Proveedor continuidad', [
            'linea_id' => $linea->id,
            'hodometro_inicial' => 1000,
        ]);

        $response = $this->postElongacion($user, $this->payloadBase('L-05', [
            'linea' => 'L-05',
            'hodometro' => 1300,
        ]));

        $response->assertRedirect(route('elongaciones.index', ['linea' => 'L-05']));

        $elongacion = Elongacion::latest('id')->firstOrFail();

        $this->assertSame($cicloActivo->id, $elongacion->cadena_ciclo_id);
        $this->assertSame('Proveedor continuidad', $elongacion->proveedor);
        $this->assertSame(300, $elongacion->hodometro_ciclo);
    }

    public function test_store_uses_previous_record_hodometer_as_interval_for_hours_worked(): void
    {
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-05');
        $cicloActivo = $this->crearCiclo('L-05', 1, 'Proveedor continuidad', [
            'linea_id' => $linea->id,
            'hodometro_inicial' => 0,
        ]);

        $this->crearElongacion($cicloActivo, [
            'hodometro' => 19355,
            'hodometro_ciclo' => 0,
            'created_at' => now()->subDays(2),
            'updated_at' => now()->subDays(2),
        ]);

        $response = $this->postElongacion($user, $this->payloadBase('L-05', [
            'linea' => 'L-05',
            'hodometro' => 20818,
        ]));

        $response->assertRedirect(route('elongaciones.index', ['linea' => 'L-05']));

        $elongacion = Elongacion::latest('id')->firstOrFail();

        $this->assertSame($cicloActivo->id, $elongacion->cadena_ciclo_id);
        $this->assertSame(1463, $elongacion->hodometro_ciclo);
    }

    public function test_store_uses_first_real_cycle_hodometer_when_cycle_base_is_zero(): void
    {
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-05');
        $cicloActivo = $this->crearCiclo('L-05', 1, 'Proveedor continuidad', [
            'linea_id' => $linea->id,
            'hodometro_inicial' => 0,
        ]);

        $this->crearElongacion($cicloActivo, [
            'hodometro' => 54082,
            'hodometro_ciclo' => 0,
            'created_at' => now()->subDay(),
            'updated_at' => now()->subDay(),
        ]);

        $response = $this->postElongacion($user, $this->payloadBase('L-05', [
            'linea' => 'L-05',
            'hodometro' => 180393,
        ]));

        $response->assertRedirect(route('elongaciones.index', ['linea' => 'L-05']));

        $elongacion = Elongacion::latest('id')->firstOrFail();

        $this->assertSame($cicloActivo->id, $elongacion->cadena_ciclo_id);
        $this->assertSame(126311, $elongacion->hodometro_ciclo);
    }

    public function test_store_rejects_manual_registration_in_closed_cycle(): void
    {
        $linea = $this->crearLinea('L-06');
        $cicloCerrado = $this->crearCiclo('L-06', 1, 'Proveedor anterior', [
            'linea_id' => $linea->id,
            'activa' => false,
            'retirada_en' => now()->subDay(),
        ]);
        $this->crearCiclo('L-06', 2, 'Proveedor actual', [
            'linea_id' => $linea->id,
            'activa' => true,
        ]);

        $response = $this->postElongacion(User::factory()->withRole(User::ROLE_TECNICO)->create(), $this->payloadBase('L-06', [
            'linea' => 'L-06',
            'cadena_ciclo_id' => $cicloCerrado->id,
        ]));

        $response->assertSessionHasErrors('cadena_ciclo_id');
        $this->assertSame(0, Elongacion::query()->count());
    }

    public function test_store_creates_internal_notification_when_elongacion_reaches_purchase_limit(): void
    {
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-04');

        $this->crearCiclo('L-04', 1, 'Proveedor compra', [
            'linea_id' => $linea->id,
        ]);

        $payload = $this->payloadBase('L-04');

        for ($i = 1; $i <= 10; $i++) {
            $payload["bombas_{$i}"] = 175.3;
            $payload["vapor_{$i}"] = 175.3;
        }

        $response = $this->postElongacion($user, $payload);

        $response->assertRedirect(route('elongaciones.index', ['linea' => 'L-04']));

        $notification = $user->fresh()->notifications()->firstOrFail();

        $this->assertSame('elongacion_purchase_alert', $notification->data['type']);
        $this->assertStringContainsString(
            'CONSIDERAR COMPRA DE CADENA PARA SU PROXIMO CAMBIO',
            $notification->data['message']
        );
    }

    public function test_store_creates_internal_notification_when_elongacion_exceeds_change_limit(): void
    {
        $user = User::factory()->withRole(User::ROLE_TECNICO)->create();
        $linea = $this->crearLinea('L-04');

        $this->crearCiclo('L-04', 1, 'Proveedor cambio', [
            'linea_id' => $linea->id,
        ]);

        $payload = $this->payloadBase('L-04');

        for ($i = 1; $i <= 10; $i++) {
            $payload["bombas_{$i}"] = 175.6;
            $payload["vapor_{$i}"] = 175.6;
        }

        $response = $this->postElongacion($user, $payload);

        $response->assertRedirect(route('elongaciones.index', ['linea' => 'L-04']));

        $notification = $user->fresh()->notifications()->firstOrFail();

        $this->assertSame('elongacion_change_alert', $notification->data['type']);
        $this->assertStringContainsString(
            'LA CADENA HA SOBREPASADO LOS LIMITES DE ELONGACION',
            $notification->data['message']
        );
    }

    private function crearLinea(string $nombre): Linea
    {
        return Linea::create([
            'nombre' => $nombre,
            'descripcion' => 'Linea de prueba',
            'tipo' => 'lavadora',
            'activo' => true,
        ]);
    }

    private function crearCiclo(string $linea, int $numero, string $proveedor, array $overrides = []): CadenaCiclo
    {
        return CadenaCiclo::create(array_merge([
            'linea' => $linea,
            'codigo' => sprintf('%s-C%03d', $linea, $numero),
            'numero_ciclo' => $numero,
            'proveedor' => $proveedor,
            'paso_inicial' => Elongacion::getPasoInicial($linea),
            'hodometro_inicial' => 0,
            'instalada_en' => now()->subDays(5),
            'activa' => true,
        ], $overrides));
    }

    private function crearElongacion(CadenaCiclo $ciclo, array $overrides = []): Elongacion
    {
        $pasoInicial = Elongacion::getPasoInicial($ciclo->linea);
        $timestamps = array_intersect_key($overrides, array_flip(['created_at', 'updated_at']));
        $data = array_diff_key($overrides, $timestamps);

        $elongacion = Elongacion::create(array_merge([
            'linea' => $ciclo->linea,
            'cadena_ciclo_id' => $ciclo->id,
            'proveedor' => $ciclo->proveedor,
            'seccion' => 'LAVADORA',
            'bombas_promedio' => $pasoInicial,
            'bombas_porcentaje' => 0,
            'vapor_promedio' => $pasoInicial,
            'vapor_porcentaje' => 0,
            'requiere_cambio' => false,
            'estado' => 'normal',
            'estado_detallado' => 'normal',
            'paso_inicial' => $pasoInicial,
            'hodometro' => 0,
            'hodometro_ciclo' => 0,
        ], $data));

        if ($timestamps) {
            $elongacion->forceFill($timestamps)->saveQuietly();
        }

        return $elongacion;
    }

    private function payloadBase(string $linea = 'L-04', array $overrides = []): array
    {
        $pasoInicial = Elongacion::getPasoInicial($linea);

        $payload = [
            'linea' => $linea,
            'hodometro' => 0,
            'juego_rodaja_bombas' => 0.10,
            'juego_rodaja_vapor' => 0.20,
        ];

        for ($i = 1; $i <= 10; $i++) {
            $payload["bombas_{$i}"] = $pasoInicial;
            $payload["vapor_{$i}"] = $pasoInicial;
        }

        return array_merge($payload, $overrides);
    }

    private function postElongacion(User $user, array $payload): TestResponse
    {
        $formToken = 'test-form-token-' . bin2hex(random_bytes(8));

        return $this->actingAs($user)
            ->withSession([
                'elongaciones.create.form_token' => $formToken,
            ])
            ->post(route('elongaciones.store'), array_merge($payload, [
                'form_token' => $formToken,
            ]));
    }
}
