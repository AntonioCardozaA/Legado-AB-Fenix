<?php

use Illuminate\Support\Facades\Route;
use App\Models\User;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\AnalisisController;
use App\Http\Controllers\AnalisisEtiquetadoraController;
use App\Http\Controllers\AnalisisLavadoraCostController;
use App\Http\Controllers\AnalisisLavadoraController;
use App\Http\Controllers\AnalisisPasteurizadoraController;
use App\Http\Controllers\AnalisisPasteurizadoraCentralHidraulicaController;
use App\Http\Controllers\ElongacionController;
use App\Http\Controllers\PlanAccionController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\LineaController;
use App\Http\Controllers\ApiController;
use App\Http\Controllers\AnalisisTendenciaMensualLavadoraController;
use App\Http\Controllers\AnalisisTendenciaMensualPasteurizadoraController;
use App\Http\Controllers\HistoricoRevisadosController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NotificationSettingsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AlertRecipientController;
use App\Http\Controllers\MttrIndicadorController;
use App\Http\Controllers\LavadoraCostController;
use App\Http\Controllers\ControlGastosController;
use App\Http\Controllers\AssistantChatController;
use App\Http\Controllers\AiObservabilityController;
use App\Http\Controllers\CronQueueController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\PasteurizadoraAiPlanReviewController;
use App\Http\Controllers\PasteurizadoraKnowledgeDocumentController;
use App\Http\Controllers\WasherAiPlanReviewController;
use App\Http\Controllers\WasherKnowledgeDocumentController;
use App\Http\Controllers\Lef52124Controller;
use App\Http\Controllers\PasteurizadoraLef52124Controller;
use App\Support\Lef52124Equipment;

/*
|--------------------------------------------------------------------------
| Ruta raíz
|--------------------------------------------------------------------------
*/
Route::get('/', function () {
    return view('welcome');
})->name('welcome');

Route::get('/cron/queue/{token}', [CronQueueController::class, 'queue'])
    ->where('token', '[A-Za-z0-9._-]+')
    ->name('cron.queue');

/*
|--------------------------------------------------------------------------
| DIAGRAMAS ANIMADOS - PRUEBA
|--------------------------------------------------------------------------
*/
Route::get('/diagramas-animados', function () {
    return view('diagram-test');
})->name('diagramas.animados');

Route::middleware(['auth', 'throttle:assistant-chat', 'pasteurizadora.excentricos.access', 'custom.permission.access'])
    ->prefix('asistente/chat')
    ->name('assistant-chat.')
    ->controller(AssistantChatController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::delete('/', 'destroy')->name('destroy');
        Route::get('/conversaciones/{conversation}', 'show')
            ->whereNumber('conversation')
            ->name('conversations.show');
        Route::delete('/conversaciones/{conversation}', 'destroyConversation')
            ->whereNumber('conversation')
            ->name('conversations.destroy');
        Route::get('/{message}/artefactos/{artifact}', 'artifact')
            ->whereNumber('message')
            ->whereNumber('artifact')
            ->name('artifact');
    });

Route::middleware(['auth', 'pasteurizadora.excentricos.access', 'custom.permission.access'])
    ->prefix('lavadoras/diagramas')->name('lavadoras.diagramas.')->group(function () {
    Route::redirect('/', '/lavadoras/diagramas/l05-l12-l13')->name('index');

    Route::get('/l04-l09', function () {
        return view('lavadoras.diagramas.l04-l09');
    })->name('l04-l09');

    Route::get('/l05-l12-l13', function () {
        return view('lavadoras.diagramas.l05-l12-l13');
    })->name('l05-l12-l13');

    Route::get('/l06-l07', function () {
        return view('lavadoras.diagramas.l06-l07');
    })->name('l06-l07');
});

/*
|--------------------------------------------------------------------------
| RUTAS PROTEGIDAS
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'pasteurizadora.access', 'technician.access', 'pasteurizadora.excentricos.access', 'custom.permission.access'])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | DASHBOARDS
    |--------------------------------------------------------------------------
    */
    Route::prefix('dashboard')->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('/tecnico', [DashboardController::class, 'tecnico'])->name('tecnico.dashboard');

        Route::get('/lavadoras', [DashboardController::class, 'lavadoraGlobal'])
            ->name('dashboard.global.lavadoras');

        Route::get('/pasteurizadoras', [DashboardController::class, 'pasteurizadoraGlobal'])
            ->name('dashboard.global.pasteurizadoras');

        Route::get('/etiquetadoras', [DashboardController::class, 'etiquetadoraGlobal'])
            ->name('dashboard.global.etiquetadoras');

        Route::get('/lavadora/operativo', [DashboardController::class, 'lavadoraOperativo'])
            ->name('dashboard.operativo.lavadora');

        Route::get('/pasteurizadora/operativo', [DashboardController::class, 'pasteurizadoraOperativo'])
            ->name('dashboard.operativo.pasteurizadora');

        Route::get('/lavadora', [DashboardController::class, 'lavadora'])
            ->name('dashboard_lavadora');

        Route::get('/pasteurizadora', [DashboardController::class, 'pasteurizadora'])
    ->name('dashboard_pasteurizadora');

        Route::get('/etiquetadora', [DashboardController::class, 'etiquetadora'])
            ->name('dashboard_etiquetadora');
  });  

    Route::prefix('lavadora')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'lavadora'])
            ->name('lavadora.dashboard');
        Route::get('/costos', [LavadoraCostController::class, 'index'])
            ->name('lavadora.costos.index');
});

Route::prefix('pasteurizadora')->group(function () {

    Route::get('/dashboard', [DashboardController::class, 'pasteurizadora'])
        ->name('pasteurizadora.dashboard');

});

    Route::prefix('etiquetadora')->group(function () {
        Route::get('/dashboard', [DashboardController::class, 'etiquetadora'])
            ->name('etiquetadora.dashboard');
    });

    Route::get('/dashboard-alias', [DashboardController::class, 'index'])
        ->name('dashboard.alias');

    Route::get('/global-search', GlobalSearchController::class)
        ->name('global-search.index');

    foreach (Lef52124Equipment::cases() as $equipment) {
        $isLavadora = $equipment === Lef52124Equipment::Lavadora;

        Route::prefix($isLavadora ? '52-12-4' : 'pasteurizadora/52-12-4')
            ->name($equipment->routePrefix())
            ->controller($isLavadora ? Lef52124Controller::class : PasteurizadoraLef52124Controller::class)
            ->group(function () use ($equipment) {
                Route::get('/', 'index')->name('index');
                Route::get('/periodos', 'periods')->name('periods');
                Route::get('/datos', 'data')->name('data');
                Route::get('/exportar/excel', 'exportExcel')->name('export');
                Route::get('/importaciones/{import}/descargar', 'download')->name('download');
                Route::get('/tendencia-'.$equipment->value, 'washerMachineTrend')->name('trend.washer-machine');
                Route::get('/costos/datos', 'costData')->name('costs.data');
                Route::post('/costos/importar', 'importCosts')->name('costs.import');
                Route::post('/importar', 'store')->name('store');
                Route::delete('/importaciones/{import}', 'destroy')->name('destroy');
            });
    }

    Route::get('/api/danos-tendencia', [DashboardController::class, 'getDanosTendenciaApi'])
        ->name('api.danos-tendencia');

    /*
    |--------------------------------------------------------------------------
    | PERFIL
    |--------------------------------------------------------------------------
    */
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    /*
    |--------------------------------------------------------------------------
    | ADMINISTRACION DE USUARIOS
    |--------------------------------------------------------------------------
    */
    Route::prefix('admin/usuarios')
        ->name('admin.users.')
        ->controller(AdminUserController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/presencia', 'presence')->name('presence');
            Route::post('/', 'store')->name('store');
            Route::get('/{user}/editar', 'edit')->name('edit');
            Route::put('/{user}', 'update')->name('update');
            Route::delete('/{user}', 'destroy')->name('destroy');
            Route::patch('/{user}/permisos', 'updatePermissions')->name('permissions.update');
        });

    Route::prefix('admin/destinatarios-alertas')
        ->name('admin.alert-recipients.')
        ->middleware('role:admin')
        ->controller(AlertRecipientController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('/{alertRecipient}', 'update')->name('update');
            Route::delete('/{alertRecipient}', 'destroy')->name('destroy');
        });

    Route::prefix('admin/mttr')
        ->name('admin.mttr.')
        ->middleware('role:'.User::ROLE_ADMIN)
        ->controller(MttrIndicadorController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::put('/', 'update')->name('update');
        });

    Route::prefix('admin/control-gastos')
        ->name('admin.costos.')
        ->controller(ControlGastosController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/catalogo', 'storeCatalogItem')->name('catalog.store');
            Route::put('/catalogo/{item}', 'updateCatalogItem')->name('catalog.update');
            Route::patch('/catalogo/{item}/toggle', 'toggleCatalogItem')->name('catalog.toggle');
            Route::delete('/catalogo/{item}', 'destroyCatalogItem')->name('catalog.destroy');
            Route::post('/reglas', 'storeRule')->name('rules.store');
            Route::put('/reglas/{rule}', 'updateRule')->name('rules.update');
            Route::delete('/reglas/{rule}', 'destroyRule')->name('rules.destroy');
            Route::post('/presupuestos', 'upsertBudget')->name('budgets.upsert');
        });

    Route::get('/admin/observabilidad-ia', [AiObservabilityController::class, 'index'])
        ->name('admin.ai-observability.index');

    /*
    |--------------------------------------------------------------------------
    | HISTÓRICO DE REVISADOS
    |--------------------------------------------------------------------------
    */
    Route::prefix('historico-revisados')
        ->name('historico-revisados.')
        ->controller(HistoricoRevisadosController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');

            Route::post('/reset-estadisticas', 'resetEstadisticas')->name('reset-estadisticas');
            Route::get('/check-reset-status', 'checkResetStatus')->name('check-reset-status');
        });

    /*
    |--------------------------------------------------------------------------
    | ANÁLISIS LAVADORA
    |--------------------------------------------------------------------------
    */
    Route::prefix('analisis-lavadora')
        ->name('analisis-lavadora.')
        ->controller(AnalisisLavadoraController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/seleccionar-linea', 'selectLinea')->name('select-linea');
            Route::get('/crear/{linea}', 'createWithLinea')->where('linea', '[0-9]+')->name('create');
            Route::get('/crear-rapido', 'createQuick')->name('create-quick');
            Route::get('/revision-general/{linea}', 'createRevisionGeneral')
                ->where('linea', '[0-9]+')
                ->name('revision-general.create');
            Route::post('/revision-general/{linea}', 'storeRevisionGeneral')
                ->where('linea', '[0-9]+')
                ->name('revision-general.store');
            Route::post('/', 'store')->name('store');

            Route::get('/historial', 'historial')->name('historial');

            Route::get('/get-componentes-por-linea', 'getComponentesPorLineaAjax')
                ->name('get-componentes-por-linea');

            Route::get('/get-reductores-por-linea', 'getReductoresPorLineaPublic')
                ->name('get-reductores-por-linea');

            Route::get('/get-servo-reductores-por-linea', 'getReductoresPorLineaPublic')
                ->name('get-servo-reductores-por-linea');

            Route::get('/{analisislavadora}/editar', 'edit')
                ->where('analisislavadora', '[0-9]+')
                ->name('edit');

            Route::delete('/{analisislavadora}/foto/{fotoIndex}', 'deleteFoto')
                ->where('analisislavadora', '[0-9]+')
                ->where('fotoIndex', '[0-9]+')
                ->name('delete-foto');

            Route::put('/{analisislavadora}', 'update')
                ->where('analisislavadora', '[0-9]+')
                ->name('update');

            Route::patch('/{analisislavadora}/correccion', 'updateCorrectionStatus')
                ->where('analisislavadora', '[0-9]+')
                ->name('correccion.update');

            Route::delete('/{analisislavadora}', 'destroy')
                ->where('analisislavadora', '[0-9]+')
                ->name('destroy');

            Route::prefix('/{analisislavadora}/costos')
                ->where(['analisislavadora' => '[0-9]+'])
                ->name('costos.')
                ->controller(AnalisisLavadoraCostController::class)
                ->group(function () {
                    Route::get('/', 'manage')->name('manage');
                    Route::post('/manuales', 'storeManual')->name('manual.store');
                    Route::delete('/manuales/{costEntry}', 'destroyManual')
                        ->where('costEntry', '[0-9]+')
                        ->name('manual.destroy');
                    Route::post('/automaticos/sincronizar', 'syncAutomaticCosts')
                        ->name('automatic.sync');
                    Route::post('/automaticos/{rule}/desactivar', 'disableAutomaticRule')
                        ->where('rule', '[0-9]+')
                        ->name('automatic.disable');
                    Route::delete('/automaticos/{rule}/desactivar', 'enableAutomaticRule')
                        ->where('rule', '[0-9]+')
                        ->name('automatic.enable');
                });

            Route::get('/{analisislavadora}', 'show')
                ->where('analisislavadora', '[0-9]+')
                ->name('show');
        });

    /*
    |--------------------------------------------------------------------------
    | ANALISIS ETIQUETADORA
    |--------------------------------------------------------------------------
    */
    Route::prefix('analisis-etiquetadora')
        ->name('analisis-etiquetadora.')
        ->controller(AnalisisEtiquetadoraController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/seleccionar-linea', 'selectLinea')->name('select-linea');
            Route::get('/crear/{linea}', 'createWithLinea')->where('linea', '[0-9]+')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/historial', 'historial')->name('historial');
            Route::get('/historial-del-analisis', 'historialAnalisis')->name('historial-analisis');

            Route::get('/{analisisetiquetadora}/editar', 'edit')
                ->where('analisisetiquetadora', '[0-9]+')
                ->name('edit');

            Route::put('/{analisisetiquetadora}', 'update')
                ->where('analisisetiquetadora', '[0-9]+')
                ->name('update');

            Route::delete('/{analisisetiquetadora}/foto/{fotoIndex}', 'deleteFoto')
                ->where('analisisetiquetadora', '[0-9]+')
                ->where('fotoIndex', '[0-9]+')
                ->name('delete-foto');

            Route::delete('/{analisisetiquetadora}', 'destroy')
                ->where('analisisetiquetadora', '[0-9]+')
                ->name('destroy');

            Route::get('/{analisisetiquetadora}', 'show')
                ->where('analisisetiquetadora', '[0-9]+')
                ->name('show');
        });

    /*
    |--------------------------------------------------------------------------
    | ANÁLISIS TENDENCIA MENSUAL LAVADORA
    |--------------------------------------------------------------------------
    */
    Route::prefix('analisis-tendencia-mensual')
        ->name('analisis-tendencia-mensual.lavadora.')
        ->controller(AnalisisTendenciaMensualLavadoraController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/52-12-4', 'index52124')->name('analisis-52-12-4');
            Route::get('/30-14-7', 'index30147')->name('analisis-30-14-7');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{analisis}', 'show')
                ->whereNumber('analisis')
                ->name('show');
        });

    /*
    |--------------------------------------------------------------------------
    | PASTEURIZADORA
    |--------------------------------------------------------------------------
    */
    Route::prefix('pasteurizadora')->name('pasteurizadora.')->group(function () {
        Route::prefix('analisis-pasteurizadora')
            ->name('analisis-pasteurizadora.')
            ->controller(AnalisisPasteurizadoraController::class)
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/seleccionar-linea', 'selectLinea')->name('select-linea');
                Route::get('/excentricos', 'excentricosIndex')->name('excentricos.index');

                Route::get('/crear/{linea}', 'createWithLinea')
                    ->whereNumber('linea')
                    ->name('create');

                Route::get('/crear', 'create')->name('create-legacy');
                Route::get('/crear-rapido', 'createQuick')->name('create-quick');

                Route::post('/', 'store')->name('store');
                Route::post('/store-quick', 'storeQuick')->name('store-quick');

                Route::get('/historial', 'historial')->name('historial');
                Route::get('/historico-revisados', 'historicoRevisados')->name('historico-revisados');

                Route::get('/plan-accion', 'planAccion')->name('plan-accion.index');
                Route::get('/plan-accion/create', 'createPlanAccion')->name('plan-accion.create');
                Route::post('/plan-accion/update', 'updatePlanAccion')->name('plan-accion.update');

                Route::get('/export/excel', 'exportExcel')->name('export.excel');
                Route::get('/export/pdf', 'exportPdf')->name('export.pdf');
                Route::post('/export-process', 'exportProcess')->name('export-process');

                Route::get('/ajax/componentes', 'getComponentesPorLineaAjax')->name('ajax.componentes');
                Route::post('/ajax/remaining-components', 'getRemainingComponentsAjax')->name('ajax.remaining-components');
                Route::post('/ajax/revision-context', 'getRevisionContextAjax')->name('ajax.revision-context');
                Route::post('/ajax/piezas-disponibles', 'getPiezasDisponiblesAjax')->name('ajax.piezas-disponibles');
                Route::get('/ajax/actividades', 'getActividadesPorModulo')->name('ajax.actividades');
                Route::get('/ajax/estadisticas', 'getEstadisticasComponentesAjax')->name('ajax.estadisticas');

                Route::get('/{analisispasteurizadora}', 'show')
                    ->whereNumber('analisispasteurizadora')
                    ->name('show');

                Route::get('/{analisispasteurizadora}/editar', 'edit')
                    ->whereNumber('analisispasteurizadora')
                    ->name('edit');

                Route::put('/{analisispasteurizadora}', 'update')
                    ->whereNumber('analisispasteurizadora')
                    ->name('update');

                Route::delete('/{analisispasteurizadora}', 'destroy')
                    ->whereNumber('analisispasteurizadora')
                    ->name('destroy');

                Route::post('/crear-lineas', 'crearLineasPasteurizadora')
                    ->name('crear-lineas');

                Route::delete('/{analisispasteurizadora}/foto/{fotoIndex}', 'deleteFoto')
                    ->whereNumber('analisispasteurizadora')
                    ->whereNumber('fotoIndex')
                    ->name('delete-foto');
            });

        Route::prefix('central-hidraulica')
            ->name('central-hidraulica.')
            ->controller(AnalisisPasteurizadoraCentralHidraulicaController::class)
            ->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('/seleccionar-linea', 'selectLinea')->name('select-linea');

                Route::get('/crear/{linea}', 'createWithLinea')
                    ->whereNumber('linea')
                    ->name('create');

                Route::get('/crear', 'create')->name('create-legacy');
                Route::get('/crear-rapido', 'createQuick')->name('create-quick');

                Route::post('/', 'store')->name('store');
                Route::post('/store-quick', 'storeQuick')->name('store-quick');

                Route::get('/historial', 'historial')->name('historial');
                Route::get('/historico-revisados', 'historicoRevisados')->name('historico-revisados');

                Route::get('/export/excel', 'exportExcel')->name('export.excel');
                Route::get('/export/pdf', 'exportPdf')->name('export.pdf');
                Route::post('/export-process', 'exportProcess')->name('export-process');

                Route::get('/ajax/componentes', 'getComponentesPorLineaAjax')->name('ajax.componentes');
                Route::post('/ajax/remaining-components', 'getRemainingComponentsAjax')->name('ajax.remaining-components');
                Route::post('/ajax/revision-context', 'getRevisionContextAjax')->name('ajax.revision-context');
                Route::post('/ajax/piezas-disponibles', 'getPiezasDisponiblesAjax')->name('ajax.piezas-disponibles');
                Route::get('/ajax/actividades', 'getActividadesPorContexto')->name('ajax.actividades');
                Route::get('/ajax/estadisticas', 'getEstadisticasComponentesAjax')->name('ajax.estadisticas');

                Route::get('/{analisispasteurizadora}', 'show')
                    ->whereNumber('analisispasteurizadora')
                    ->name('show');

                Route::get('/{analisispasteurizadora}/editar', 'edit')
                    ->whereNumber('analisispasteurizadora')
                    ->name('edit');

                Route::put('/{analisispasteurizadora}', 'update')
                    ->whereNumber('analisispasteurizadora')
                    ->name('update');

                Route::delete('/{analisispasteurizadora}', 'destroy')
                    ->whereNumber('analisispasteurizadora')
                    ->name('destroy');

                Route::delete('/{analisispasteurizadora}/foto/{fotoIndex}', 'deleteFoto')
                    ->whereNumber('analisispasteurizadora')
                    ->whereNumber('fotoIndex')
                    ->name('delete-foto');
            });
    });

    /*
    |--------------------------------------------------------------------------
    | ANÁLISIS TENDENCIA MENSUAL PASTEURIZADORA
    |--------------------------------------------------------------------------
    */
    Route::prefix('analisis-tendencia-mensual/pasteurizadora')
        ->name('analisis-tendencia-mensual.pasteurizadora.')
        ->controller(AnalisisTendenciaMensualPasteurizadoraController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/52-12-4', 'index52124')->name('analisis-52-12-4');
            Route::get('/30-14-7', 'index30147')->name('analisis-30-14-7');
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{analisis}', 'show')
                ->whereNumber('analisis')
                ->name('show');
        });

    /*
    |--------------------------------------------------------------------------
    | ANÁLISIS ORIGINAL
    |--------------------------------------------------------------------------
    */
    Route::prefix('analisis')
        ->name('analisis.')
        ->controller(AnalisisController::class)
        ->group(function () {
            Route::get('/nuevo', 'seleccionarLinea')->name('nuevo');
            Route::get('/{linea}/seleccionar-componente', 'seleccionarComponente')
                ->whereNumber('linea')
                ->name('seleccionar-componente');

            Route::get('/{linea}/crear/{componente}', 'crear')
                ->whereNumber('linea')
                ->whereNumber('componente')
                ->name('crear');

            Route::get('numeros-r/{categoria}', 'getNumerosR')->name('numeros-r');

            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::get('/linea/{linea}', 'porLinea')->name('porLinea');
            Route::get('/exportar/excel', 'exportarExcel')->name('exportar.excel');
            Route::get('/analisis/exportar/lavadoras', 'exportarTodas')->name('analisis.exportar.lavadoras');
            Route::get('/estadisticas', 'estadisticas')->name('estadisticas');
            Route::get('/{analisis}/pdf', 'exportPdf')->whereNumber('analisis')->name('exportar.pdf');
            Route::post('/{analisis}/eliminar-foto', 'eliminarFoto')->name('eliminar-foto');
            Route::get('/linea/{linea}/componentes', 'getComponentes')->name('linea.componentes');
            Route::get('/componente/{componente}/reductores', 'getReductores')->name('componente.reductores');

            Route::get('/{analisis}', 'show')->whereNumber('analisis')->name('show');
            Route::get('/{analisis}/edit', 'edit')->whereNumber('analisis')->name('edit');
            Route::put('/{analisis}', 'update')->whereNumber('analisis')->name('update');
            Route::delete('/{analisis}', 'destroy')->whereNumber('analisis')->name('destroy');
        });

    /*
    |--------------------------------------------------------------------------
    | ELONGACIÓN RELACIONADA CON ANÁLISIS
    |--------------------------------------------------------------------------
    */
    Route::get('analisis/{analisis}/elongacion', [ElongacionController::class, 'create'])
        ->name('analisis.elongacion.create');

    Route::post('analisis/{analisis}/elongacion', [ElongacionController::class, 'store'])
        ->name('analisis.elongacion.store');

    /*
    |--------------------------------------------------------------------------
    | API
    |--------------------------------------------------------------------------
    */
    Route::prefix('api')->name('api.')->group(function () {
        Route::get('categorias/{categoria}/numeros-r', [AnalisisController::class, 'getNumerosR'])
            ->name('categorias.numeros-r');
        Route::get('estadisticas/dashboard', [ApiController::class, 'dashboard'])
            ->name('estadisticas.dashboard');
        Route::get('analisis/tendencia/{linea}', [ApiController::class, 'tendenciaLinea'])
            ->name('analisis.tendencia');

        Route::prefix('pasteurizadora')->name('pasteurizadora.')->group(function () {
            Route::get('componentes/{linea}', [AnalisisPasteurizadoraController::class, 'apiGetComponentes'])
                ->name('componentes');
            Route::get('estadisticas/{linea}', [AnalisisPasteurizadoraController::class, 'apiGetEstadisticas'])
                ->name('estadisticas');
            Route::get('analisis-52-12-4', [AnalisisPasteurizadoraController::class, 'apiGetAnalisis52124'])
                ->name('analisis-52-12-4');
        });

        Route::prefix('etiquetadora')->name('etiquetadora.')->group(function () {
            Route::get('componentes/{linea}', [AnalisisEtiquetadoraController::class, 'apiGetComponentes'])
                ->name('componentes');
            Route::get('estadisticas/{linea}', [AnalisisEtiquetadoraController::class, 'apiGetEstadisticas'])
                ->name('estadisticas');
        });
    });

    /*
    |--------------------------------------------------------------------------
    | PLAN DE ACCIÓN
    |--------------------------------------------------------------------------
    */
    Route::get('/plan-accion/dashboard', [PlanAccionController::class, 'dashboard'])
        ->name('plan-accion.dashboard');

    Route::get('/plan-accion/por-lavadora/{lavadora}', [PlanAccionController::class, 'porLavadora'])
        ->name('plan-accion.por-lavadora');

    Route::post('/plan-accion/{id}/notificar', [PlanAccionController::class, 'notificar'])
        ->name('plan-accion.notificar');

    Route::get('/plan-accion/notificaciones-pendientes', [PlanAccionController::class, 'notificacionesPendientes'])
        ->name('plan-accion.notificaciones-pendientes');

    Route::post('/plan-accion/notificacion/{id}/marcar-leida', [PlanAccionController::class, 'marcarNotificacionLeida'])
        ->name('plan-accion.notificacion.marcar-leida');

    Route::get('/plan-accion/lavadora', [PlanAccionController::class, 'planAccion'])
        ->name('plan-accion.lavadora.index');

    Route::post('/plan-accion/lavadora/edit', [PlanAccionController::class, 'editarPlanAccion'])
        ->name('plan-accion.lavadora.edit');

    Route::post('/plan-accion/lavadora/update', [PlanAccionController::class, 'updatePlanAccion'])
        ->name('plan-accion.lavadora.update');

    Route::post('/plan-accion/lavadora/destroy', [PlanAccionController::class, 'destroyPlanAccion'])
        ->name('plan-accion.lavadora.destroy');

    Route::post('/plan-accion/{id}/checklist', [PlanAccionController::class, 'checklist'])
        ->name('plan-accion.checklist');

    Route::resource('plan-accion', PlanAccionController::class);

    Route::prefix('plan-accion/ai/lavadora')
        ->name('plan-accion.ai.')
        ->controller(WasherAiPlanReviewController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{planAccion}', 'show')->name('review');
            Route::post('/{planAccion}/approve', 'approve')->name('approve');
            Route::post('/{planAccion}/reject', 'reject')->name('reject');
            Route::post('/{planAccion}/request-information', 'requestInformation')->name('request-information');
            Route::post('/{planAccion}/regenerate', 'regenerate')->name('regenerate');
        });

    Route::prefix('plan-accion/ai/pasteurizadora')
        ->name('plan-accion.ai.pasteurizadora.')
        ->controller(PasteurizadoraAiPlanReviewController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{planAccion}', 'show')->name('review');
            Route::post('/{planAccion}/approve', 'approve')->name('approve');
            Route::post('/{planAccion}/reject', 'reject')->name('reject');
            Route::post('/{planAccion}/request-information', 'requestInformation')->name('request-information');
            Route::post('/{planAccion}/regenerate', 'regenerate')->name('regenerate');
        });

    Route::prefix('lavadora/documentos-conocimiento')
        ->name('lavadora.knowledge-documents.')
        ->controller(WasherKnowledgeDocumentController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/crear', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('/{document}/reindex', 'reindex')->name('reindex');
        });

    Route::prefix('pasteurizadora/documentos-conocimiento')
        ->name('pasteurizadora.knowledge-documents.')
        ->controller(PasteurizadoraKnowledgeDocumentController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/crear', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::post('/{document}/reindex', 'reindex')->name('reindex');
        });

    /*
    |--------------------------------------------------------------------------
    | NOTIFICACIONES
    |--------------------------------------------------------------------------
    */
    Route::get('/notificaciones/configuracion', [NotificationSettingsController::class, 'index'])
        ->name('notificaciones.configuracion');

    Route::put('/notificaciones/configuracion', [NotificationSettingsController::class, 'update'])
        ->name('notificaciones.configuracion.update');

    Route::post('/notificaciones/verify-phone', [NotificationSettingsController::class, 'verifyPhone'])
        ->name('notificaciones.verify.phone');

    /*
    |--------------------------------------------------------------------------
    | REPORTES
    |--------------------------------------------------------------------------
    */
    Route::prefix('reportes')
        ->name('reportes.')
        ->controller(ReporteController::class)
        ->group(function () {
            Route::get('/', 'index')->name('index');

            Route::get('/show', 'show')->name('show');
            Route::get('/show/{lineaId}', 'show')->name('show.linea');

            Route::get('/elongacion', 'elongacion')->name('elongacion');
            Route::get('/componentes', 'componentes')->name('componentes');
            Route::get('/paros', 'paros')->name('paros');
            Route::get('/pasteurizadora', 'pasteurizadora')->name('pasteurizadora');

            Route::get('/export/pdf', [ReporteController::class, 'exportar'])
                ->name('export-pdf');

            Route::get('/export/excel', [ReporteController::class, 'exportar'])
                ->name('export-excel');
        });

    /*
    |--------------------------------------------------------------------------
    | LÍNEAS
    |--------------------------------------------------------------------------
    */
    Route::resource('lineas', LineaController::class);

    Route::patch('/lineas/{linea}/toggle', [LineaController::class, 'toggleActivo'])
        ->name('lineas.toggle');

    /*
    |--------------------------------------------------------------------------
    | NOTIFICACIONES Y PERFIL
    |--------------------------------------------------------------------------
    */
    Route::get('/profile/notifications', [NotificationSettingsController::class, 'index'])
        ->name('profile.notifications');

    Route::put('/profile/notifications', [NotificationSettingsController::class, 'update'])
        ->name('profile.notifications.update');

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->name('notifications.index');

    Route::get('/notifications/{id}/open', [NotificationController::class, 'open'])
        ->name('notifications.open');

    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])
        ->name('notifications.read');

    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');

    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount'])
        ->name('notifications.unread-count');
});

/*
|--------------------------------------------------------------------------
| ELONGACIONES SIN AUTH
|--------------------------------------------------------------------------
*/
Route::middleware(['web', 'auth', 'pasteurizadora.excentricos.access', 'custom.permission.access'])
    ->prefix('elongaciones')
    ->name('elongaciones.')
    ->controller(ElongacionController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/alertas-whatsapp', 'alertasWhatsapp')->name('alertas-whatsapp.index');
        Route::post('/alertas-whatsapp/enviar', 'enviarAlertaWhatsappManual')->name('alertas-whatsapp.send');
        Route::get('/create', 'create')->name('create');
        Route::post('/', 'store')->name('store');
        Route::get('/comparacion-ciclos', 'comparacionCiclos')->name('ciclos.comparacion');
        Route::get('/ciclos/{ciclo}', 'showCiclo')->name('ciclos.show');
        Route::get('/ultima-lectura/{linea}', 'ultimaLectura')->name('ultima-lectura');
        Route::get('/{elongacion}', 'show')->name('show');
        Route::get('/{elongacion}/edit', 'edit')->name('edit');
        Route::put('/{elongacion}', 'update')->name('update');
        Route::delete('/{elongacion}', 'destroy')->name('destroy');
        Route::get('/reportes/elongaciones', 'reporte')->name('reporte');
        Route::get('/reportes/elongaciones/{linea}', 'reporte')->name('reporte.linea');
    });

/*
|--------------------------------------------------------------------------
| RUTA PARA PRUEBAS
|--------------------------------------------------------------------------
*/
Route::get('/test-notifications/{planId}', function ($planId) {
    if (app()->environment('local')) {
        $service = app(\App\Services\NotificationService::class);
        $resultados = $service->enviarNotificacionesManuales($planId);

        return response()->json($resultados);
    }

    abort(404);
});

/*
|--------------------------------------------------------------------------
| AUTENTICACIÓN
|--------------------------------------------------------------------------
*/
require __DIR__ . '/auth.php';
