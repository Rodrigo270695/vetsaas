<?php

namespace App\Http\Controllers;

use App\Exports\PacientesImportTemplateXlsx;
use App\Exports\PacientesXlsxExport;
use App\Grooming\GroomingCatalogoMode;
use App\Grooming\GroomingCatalogoServicio;
use App\Hotel\HotelCatalogoMode;
use App\Hotel\HotelCatalogoTipoEstancia;
use App\Http\Controllers\Concerns\LogsAuditExports;
use App\Http\Controllers\Concerns\ResolvesClinicPdfBranding;
use App\Http\Requests\PacienteRequest;
use App\Models\Cita;
use App\Models\Cirugia;
use App\Models\ClinicaAsesorada;
use App\Models\ClinicSetting;
use App\Models\Consulta;
use App\Models\Antipulga;
use App\Models\ControlClinico;
use App\Models\Defuncion;
use App\Models\Triaje;
use App\Support\Clinica\HistorialTimelineResumen;
use App\Support\Clinica\TriajeCatalogo;
use App\Models\Desparasitacion;
use App\Models\ConsultaCargo;
use App\Models\DocumentoAutorizacionEnvio;
use App\Models\DocumentoAutorizacionPlantilla;
use App\Models\Farmaco;
use App\Models\FelSerie;
use App\Models\GroomingServicio;
use App\Models\GroomingTurno;
use App\Models\HistoriaClinica;
use App\Models\HotelEstancia;
use App\Models\HotelTipoEstancia;
use App\Models\Internamiento;
use App\Models\Paciente;
use App\Models\PedidoLaboratorio;
use App\Models\PedidoLaboratorioLinea;
use App\Models\Propietario;
use App\Models\Receta;
use App\Models\RecetaLinea;
use App\Models\Sede;
use App\Models\ServicioClinico;
use App\Models\User;
use App\Models\VacunaAplicada;
use App\Models\Venta;
use App\Services\Clinica\PacienteImportService;
use App\Services\PetPass\AlmaPetHandoffClient;
use App\Support\Clinica\PacienteSearch;
use App\Support\Clinica\PublicClinicalHistoryPayload;
use App\Support\Pacientes\PacienteEspecieRazaCatalogo;
use App\Support\Pdf\HistorialClinicoPdfBuilder;
use App\Support\Tenancy\TenantModuleAccess;
use App\Tenancy\TenantManager;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PacienteController extends Controller
{
    use LogsAuditExports;
    use ResolvesClinicPdfBranding;

    private const PER_PAGE_OPTIONS = [10, 15, 20, 25, 50, 100];

    private const SORTABLE_COLUMNS = [
        'nombre',
        'especie',
        'propietario',
        'activo',
        'created_at',
    ];

    private const ESTADO_OPTIONS = ['todos', 'activo', 'inactivo'];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->string('search', ''));
        $perPageRequested = (int) $request->integer('per_page', 10);
        $perPage = in_array($perPageRequested, self::PER_PAGE_OPTIONS, true)
            ? $perPageRequested
            : 10;

        $sort = (string) $request->string('sort', '');
        $direction = strtolower((string) $request->string('direction', 'desc'));
        $sortValid = in_array($sort, self::SORTABLE_COLUMNS, true);
        $directionValid = in_array($direction, ['asc', 'desc'], true);

        $estado = (string) $request->string('estado', 'todos');
        if (! in_array($estado, self::ESTADO_OPTIONS, true)) {
            $estado = 'todos';
        }

        $modoAsesora = ClinicSetting::modoAsesoraActivo();
        $clinicaAsesoradaId = trim((string) $request->string('clinica_asesorada_id', ''));
        if (! $modoAsesora || $clinicaAsesoradaId === '') {
            $clinicaAsesoradaId = null;
        }

        $canAudit = $request->user()?->can('audit-trail.view') ?? false;

        $with = [
            'propietario:id,nombres,apellidos,razon_social',
            'historiaClinica:id,paciente_id,codigo',
        ];
        if ($modoAsesora) {
            $with[] = 'clinicaAsesorada:id,nombre';
        }

        $query = Paciente::query()->with($with);

        if ($sort === 'propietario') {
            $query->leftJoin('propietarios as p', 'p.id', '=', 'pacientes.propietario_id')
                ->orderByRaw(
                    'COALESCE(p.razon_social, TRIM(CONCAT(COALESCE(p.nombres,\'\'),\' \',COALESCE(p.apellidos,\'\')))) '
                    .($directionValid ? $direction : 'asc'),
                )
                ->select('pacientes.*');
        } elseif ($sortValid) {
            $query->orderBy('pacientes.'.$sort, $directionValid ? $direction : 'asc');
            $query->orderByDesc('pacientes.created_at');
        } else {
            $query->orderByDesc('pacientes.created_at');
        }

        if ($canAudit) {
            $query->with([
                'creadoPor:id,name,email',
                'actualizadoPor:id,name,email',
            ]);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('pacientes.nombre', 'ILIKE', "%{$search}%")
                    ->orWhere('pacientes.especie', 'ILIKE', "%{$search}%")
                    ->orWhere('pacientes.microchip', 'ILIKE', "%{$search}%")
                    ->orWhereHas('historiaClinica', function ($qHc) use ($search) {
                        $qHc->where('codigo', 'ILIKE', "%{$search}%");
                    })
                    ->orWhereHas('propietario', function ($q2) use ($search) {
                        $q2->where('nombres', 'ILIKE', "%{$search}%")
                            ->orWhere('apellidos', 'ILIKE', "%{$search}%")
                            ->orWhere('razon_social', 'ILIKE', "%{$search}%")
                            ->orWhere('telefono', 'ILIKE', "%{$search}%");
                    });
            });
        }

        if ($estado === 'activo') {
            $query->where('pacientes.activo', true);
        } elseif ($estado === 'inactivo') {
            $query->where('pacientes.activo', false);
        }

        if ($clinicaAsesoradaId !== null) {
            $query->where('pacientes.clinica_asesorada_id', $clinicaAsesoradaId);
        }

        [$especie, $raza] = $this->applyEspecieRazaFilters($query, $request);

        $pacientes = $query->paginate($perPage)->withQueryString();

        $propietariosOpciones = Propietario::query()
            ->orderBy('nombres')
            ->orderBy('apellidos')
            ->limit(500)
            ->get(['id', 'nombres', 'apellidos', 'razon_social']);

        $clinicasAsesoradasOpciones = [];
        if ($modoAsesora) {
            $clinicasAsesoradasOpciones = ClinicaAsesorada::query()
                ->orderByDesc('activo')
                ->orderBy('nombre')
                ->get(['id', 'nombre', 'activo']);
        }

        return Inertia::render('clinica/pacientes/index', [
            'pacientes' => $pacientes,
            'propietarios_opciones' => $propietariosOpciones,
            'clinicas_asesoradas_opciones' => $clinicasAsesoradasOpciones,
            'modo_asesora' => $modoAsesora,
            'especie_raza_catalogo' => PacienteEspecieRazaCatalogo::payload(),
            'filters' => [
                'search' => $search,
                'per_page' => $perPage,
                'sort' => $sortValid ? $sort : null,
                'direction' => $sortValid && $directionValid ? $direction : null,
                'estado' => $estado,
                'clinica_asesorada_id' => $clinicaAsesoradaId,
                'especie' => $especie,
                'raza' => $raza,
            ],
            'stats' => [
                'total' => Paciente::count(),
                'activos' => Paciente::where('activo', true)->count(),
                'inactivos' => Paciente::where('activo', false)->count(),
                'coincidencias' => $pacientes->total(),
            ],
        ]);
    }

    public function catalogoEspecieRaza(Request $request): JsonResponse
    {
        abort_unless($request->user()?->can('pacientes.view') ?? false, 403);

        return response()->json(PacienteEspecieRazaCatalogo::payload());
    }

    public function show(Request $request, Paciente $paciente): Response
    {
        abort_unless($request->user()?->can('pacientes.view') ?? false, 403);

        \App\Support\Clinica\PacientePesoDesdeAtencion::sync($paciente);

        $paciente->load(['propietario:id,nombres,apellidos,razon_social,telefono,tipo_documento,numero_documento,email']);
        \App\Support\Clinica\HistoriaClinicaCodigo::ensure($paciente);
        $paciente->load(['historiaClinica:id,paciente_id,codigo,numero']);

        $user = $request->user();
        $canVerConsultas = $user?->can('historias-clinicas.view') ?? false;
        $canCrearConsulta = $user?->can('historias-clinicas.create') ?? false;
        $canEditarConsulta = $user?->can('historias-clinicas.update') ?? false;
        $canEliminarConsulta = $user?->can('historias-clinicas.delete') ?? false;
        $canVerVacunas = $user?->can('vacunaciones.view') ?? false;
        $canCrearVacuna = $user?->can('vacunaciones.create') ?? false;
        $canEditarVacuna = $user?->can('vacunaciones.update') ?? false;
        $canPetPassRegister = ($user?->can('petpass.register') ?? false)
            && (bool) config('petpass.enabled', false)
            && filled(config('petpass.handoff_secret'))
            && filled(config('petpass.base_url'));

        $ownerHasDocument = filled($paciente->propietario?->tipo_documento)
            && filled(trim((string) ($paciente->propietario?->numero_documento ?? '')));

        $tz = (string) config('app.timezone');

        $timeline = $this->buildPacienteTimeline(
            $paciente,
            $user,
            $canVerConsultas,
            $canVerVacunas,
            $canEditarVacuna,
            $tz,
        );

        $consultasParaLab = [];
        if ($canVerConsultas) {
            $hcForLab = HistoriaClinica::query()->where('paciente_id', $paciente->id)->first();
            if ($hcForLab !== null) {
                $consultasParaLab = $hcForLab->consultas()
                    ->orderByDesc('atendido_at')
                    ->limit(30)
                    ->get(['id', 'atendido_at', 'motivo', 'cerrada_at'])
                    ->map(fn ($c): array => [
                        'id' => $c->id,
                        'label' => trim(
                            ($c->atendido_at?->timezone($tz)->format('d/m/Y H:i') ?? '—')
                            .' · '
                            .(Str::limit(trim((string) ($c->motivo ?? '')), 60) ?: 'Consulta')
                        ),
                        'abierta' => $c->cerrada_at === null,
                    ])
                    ->values()
                    ->all();
            }
        }

        $canLabCreate = $user?->can('laboratorio.create') ?? false;
        $canLabView = $user?->can('laboratorio.view') ?? false;
        $canLabDelete = ($user?->can('laboratorio.delete') ?? false) || $canLabCreate;
        $canCrearCita = $user?->can('citas.create') ?? false;

        $archivosSubidos = [];
        if ($canLabView) {
            $pedidosSueltos = PedidoLaboratorio::query()
                ->where('paciente_id', $paciente->id)
                ->whereNull('consulta_id')
                ->when(
                    Schema::hasColumn('pedidos_laboratorio', 'origen_id'),
                    fn ($q) => $q->whereNull('origen_id'),
                )
                ->with(['lineas' => fn ($q) => $q->orderBy('orden')])
                ->orderByDesc('solicitado_at')
                ->limit(100)
                ->get();

            foreach ($pedidosSueltos as $pedido) {
                foreach ($pedido->lineas as $linea) {
                    if ($linea->resultado_archivo_url === null) {
                        continue;
                    }

                    $archivosSubidos[] = [
                        'id' => $linea->id,
                        'nombre_examen' => $linea->nombre_examen,
                        'resultado_at' => $linea->resultado_at?->timezone($tz)->toDateString(),
                        'resultado_archivo_url' => $linea->resultado_archivo_url,
                        'resultado_archivo_original_name' => $linea->resultado_archivo_original_name,
                        'archivo_kind' => $this->resultadoArchivoKind(
                            $linea->resultado_archivo_original_name,
                            $linea->resultado_archivo_path,
                        ),
                    ];
                }
            }
        }

        $tenantId = tenant_id();
        $pacientesOpcionesModal = [[
            'id' => $paciente->id,
            'nombre' => $paciente->nombre,
            'propietario' => $paciente->propietario === null ? null : [
                'id' => $paciente->propietario->id,
                'nombres' => $paciente->propietario->nombres,
                'apellidos' => $paciente->propietario->apellidos,
                'razon_social' => $paciente->propietario->razon_social,
            ],
        ]];

        $tenantModel = app(TenantManager::class)->current()?->tenant;
        $canCrearReceta = ($user?->can('recetas.create') ?? false)
            && TenantModuleAccess::isEnabled($tenantModel, 'recetas');
        $canCrearCirugia = ($user?->can('cirugias.create') ?? false)
            && TenantModuleAccess::isEnabled($tenantModel, 'cirugias');
        $canCrearHospital = ($user?->can('hospitalizacion.create') ?? false)
            && TenantModuleAccess::isEnabled($tenantModel, 'hospitalizacion');
        $canCrearGrooming = ($user?->can('grooming.create') ?? false)
            && TenantModuleAccess::isEnabled($tenantModel, 'grooming');
        $canCrearHotel = ($user?->can('hotel.create') ?? false)
            && TenantModuleAccess::isEnabled($tenantModel, 'hotel');

        $sedesOpciones = [];
        $serviciosVacunaOpciones = [];
        if (
            $canVerVacunas || $canEditarVacuna || $canCrearVacuna || $canCrearCita
            || $canCrearReceta || $canCrearCirugia || $canCrearHospital
            || $canCrearGrooming || $canCrearHotel
        ) {
            $sedesOpciones = Sede::query()
                ->where('tenant_id', $tenantId)
                ->where('activa', true)
                ->orderBy('nombre')
                ->limit(100)
                ->get(['id', 'nombre', 'codigo']);

            if (($canVerVacunas || $canEditarVacuna || $canCrearVacuna) && Schema::hasTable('servicios_clinicos')) {
                $serviciosQuery = ServicioClinico::query()
                    ->where('activo', true)
                    ->with('categoria:id,nombre')
                    ->orderBy('orden')
                    ->orderBy('nombre');

                if (Schema::hasTable('servicio_clinico_productos')) {
                    $serviciosQuery->withCount('productosPaquete as productos_count');
                }

                $serviciosVacunaOpciones = $serviciosQuery
                    ->get(['id', 'nombre', 'precio_lista', 'categoria_id'])
                    ->map(static function (ServicioClinico $s): array {
                        return [
                            'id' => $s->id,
                            'nombre' => $s->nombre,
                            'precio_lista' => (string) $s->precio_lista,
                            'categoria' => $s->categoria?->nombre,
                            'productos_count' => (int) ($s->productos_count ?? 0),
                        ];
                    })
                    ->all();
            }
        }

        $serviciosClinicosOpciones = [];
        $farmacosOpciones = [];
        if ($canVerConsultas || $canEditarConsulta || $canCrearConsulta) {
            $serviciosClinicosOpciones = ServicioClinico::query()
                ->where('activo', true)
                ->orderBy('nombre')
                ->limit(500)
                ->get(['id', 'nombre']);

            $farmacosOpciones = Farmaco::query()
                ->orderBy('nombre')
                ->limit(500)
                ->get(['id', 'nombre']);
        }

        $consultasOpciones = [];
        if ($canCrearReceta || $canCrearCirugia || $canCrearHospital) {
            $consultasOpciones = Consulta::query()
                ->whereHas('historiaClinica', fn ($q) => $q->where('paciente_id', $paciente->id))
                ->with([
                    'historiaClinica:id,paciente_id',
                    'historiaClinica.paciente:id,nombre',
                ])
                ->orderByDesc('atendido_at')
                ->limit(80)
                ->get(['id', 'atendido_at', 'historia_clinica_id'])
                ->map(static function (Consulta $c): array {
                    $hc = $c->historiaClinica;

                    return [
                        'id' => $c->id,
                        'atendido_at' => $c->atendido_at?->toIso8601String() ?? '',
                        'historia_clinica_id' => $c->historia_clinica_id,
                        'historia_clinica' => $hc === null ? null : [
                            'id' => $hc->id,
                            'paciente_id' => $hc->paciente_id,
                            'paciente' => $hc->paciente === null ? null : [
                                'id' => $hc->paciente->id,
                                'nombre' => $hc->paciente->nombre,
                            ],
                        ],
                    ];
                })
                ->all();
        }

        $usuariosOpciones = [];
        if ($canCrearGrooming || $canCrearHospital) {
            $usuariosOpciones = User::query()
                ->where('tenant_id', $tenantId)
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'name']);
        }

        $groomingNuevo = null;
        if ($canCrearGrooming) {
            $catalogoPersonalizado = GroomingCatalogoMode::usaCatalogoPersonalizado();
            $groomingServicios = $catalogoPersonalizado && Schema::hasTable('grooming_servicios')
                ? GroomingServicio::query()
                    ->orderBy('orden')
                    ->orderBy('nombre')
                    ->get(['id', 'nombre', 'categoria', 'precio_lista', 'moneda', 'duracion_minutos', 'activo', 'orden'])
                    ->map(static fn (GroomingServicio $s): array => [
                        'id' => $s->id,
                        'nombre' => $s->nombre,
                        'categoria' => $s->categoria,
                        'precio_lista' => (string) $s->precio_lista,
                        'moneda' => $s->moneda,
                        'duracion_minutos' => (int) $s->duracion_minutos,
                        'activo' => (bool) $s->activo,
                        'orden' => (int) $s->orden,
                    ])
                    ->all()
                : [];

            $groomingNuevo = [
                'catalogo_personalizado' => $catalogoPersonalizado,
                'servicios' => $groomingServicios,
                'grupos' => $catalogoPersonalizado ? [] : GroomingCatalogoServicio::grupos(),
                'duraciones' => $catalogoPersonalizado
                    ? collect($groomingServicios)->mapWithKeys(
                        static fn (array $s): array => [$s['id'] => $s['duracion_minutos']],
                    )->all()
                    : GroomingCatalogoServicio::duracionesSugeridas(),
            ];
        }

        $hotelNuevo = null;
        if ($canCrearHotel) {
            $catalogoPersonalizado = HotelCatalogoMode::usaCatalogoPersonalizado();
            $hotelTipos = $catalogoPersonalizado && Schema::hasTable('hotel_tipos_estancia')
                ? HotelTipoEstancia::query()
                    ->orderBy('orden')
                    ->orderBy('nombre')
                    ->get(['id', 'nombre', 'categoria', 'codigo_legacy', 'precio_lista', 'moneda', 'activo', 'orden'])
                    ->map(static fn (HotelTipoEstancia $tipo): array => [
                        'id' => $tipo->id,
                        'nombre' => $tipo->nombre,
                        'categoria' => $tipo->categoria,
                        'codigo_legacy' => $tipo->codigo_legacy,
                        'precio_lista' => (string) $tipo->precio_lista,
                        'moneda' => $tipo->moneda,
                        'activo' => (bool) $tipo->activo,
                        'orden' => (int) $tipo->orden,
                    ])
                    ->all()
                : [];

            $hotelNuevo = [
                'catalogo_personalizado' => $catalogoPersonalizado,
                'tipos' => $hotelTipos,
                'grupos' => $catalogoPersonalizado ? [] : HotelCatalogoTipoEstancia::grupos(),
            ];
        }

        $modoAsesora = ClinicSetting::modoAsesoraActivo();

        return Inertia::render('clinica/pacientes/show', [
            'paciente' => $paciente,
            'timeline' => $timeline,
            'consultas_para_lab' => $consultasParaLab,
            'archivos_subidos' => $archivosSubidos,
            'pacientes_opciones' => $pacientesOpcionesModal,
            'sedes_opciones' => $sedesOpciones,
            'servicios_vacuna_opciones' => $serviciosVacunaOpciones,
            'servicios_clinicos_opciones' => $serviciosClinicosOpciones,
            'farmacos_opciones' => $farmacosOpciones,
            'consultas_opciones' => $consultasOpciones,
            'usuarios_opciones' => $usuariosOpciones,
            'grooming_nuevo' => $groomingNuevo,
            'hotel_nuevo' => $hotelNuevo,
            'medico_tratante_default' => $user?->name ?? '',
            'links' => [
                'nueva_consulta' => route('clinica.historias-clinicas', ['nuevo_para_paciente' => $paciente->id]),
                'nueva_control' => ($user instanceof User && Schema::hasTable('controles') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? route('clinica.pacientes.controles.create', $paciente)
                    : null,
                'control' => ($user instanceof User && Schema::hasTable('controles') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? [
                        'store_url' => route('clinica.pacientes.controles.store', $paciente),
                        'productos_url' => route('clinica.pacientes.controles.productos', $paciente),
                        'servicios_url' => route('clinica.pacientes.controles.servicios', $paciente),
                        'atendido_at' => now()->timezone((string) config('app.timezone', 'America/Lima'))->format('Y-m-d\TH:i'),
                    ]
                    : null,
                'nueva_desparasitacion' => ($user instanceof User && Schema::hasTable('desparasitaciones') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? route('clinica.pacientes.desparasitaciones.create', $paciente)
                    : null,
                'desparasitacion' => ($user instanceof User && Schema::hasTable('desparasitaciones') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? [
                        'store_url' => route('clinica.pacientes.desparasitaciones.store', $paciente),
                        'productos_url' => route('clinica.pacientes.desparasitaciones.productos', $paciente),
                        'dictar_url' => route('clinica.pacientes.desparasitaciones.dictar', $paciente),
                        'atendido_at' => now()->timezone((string) config('app.timezone', 'America/Lima'))->format('Y-m-d\TH:i'),
                    ]
                    : null,
                'nueva_antipulga' => ($user instanceof User && Schema::hasTable('antipulgas') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? route('clinica.pacientes.antipulgas.create', $paciente)
                    : null,
                'antipulga' => ($user instanceof User && Schema::hasTable('antipulgas') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? [
                        'store_url' => route('clinica.pacientes.antipulgas.store', $paciente),
                        'productos_url' => route('clinica.pacientes.antipulgas.productos', $paciente),
                        'dictar_url' => route('clinica.pacientes.antipulgas.dictar', $paciente),
                        'atendido_at' => now()->timezone((string) config('app.timezone', 'America/Lima'))->format('Y-m-d\TH:i'),
                    ]
                    : null,
                'nueva_defuncion' => ($user instanceof User && Schema::hasTable('defunciones') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? route('clinica.pacientes.defunciones.create', $paciente)
                    : null,
                'defuncion' => ($user instanceof User && Schema::hasTable('defunciones') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? [
                        'store_url' => route('clinica.pacientes.defunciones.store', $paciente),
                        'ocurrido_at' => now()->timezone((string) config('app.timezone', 'America/Lima'))->format('Y-m-d\TH:i'),
                    ]
                    : null,
                'nueva_triaje' => ($user instanceof User && Schema::hasTable('triajes') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? route('clinica.pacientes.triajes.create', $paciente)
                    : null,
                'triaje' => ($user instanceof User && Schema::hasTable('triajes') && (
                    $user->can('historias-clinicas.create')
                    || $user->can('historias-clinicas.update')
                    || $user->can('vacunaciones.create')
                    || $user->can('vacunaciones.update')
                ))
                    ? [
                        'store_url' => route('clinica.pacientes.triajes.store', $paciente),
                        'atendido_at' => now()->timezone((string) config('app.timezone', 'America/Lima'))->format('Y-m-d\TH:i'),
                    ]
                    : null,
                'nueva_aplicacion' => route('clinica.vacunaciones.index', ['prefill_paciente_id' => $paciente->id]),
                'historial_pdf' => ($canVerConsultas || $canVerVacunas)
                    ? route('clinica.pacientes.historial-clinico-pdf', $paciente)
                    : null,
                'historial_whatsapp' => ($canVerConsultas || $canVerVacunas)
                    ? route('clinica.pacientes.historial-clinico-whatsapp', $paciente)
                    : null,
                'laboratorio_rapido' => $canLabCreate
                    ? route('clinica.pacientes.laboratorio-rapido', $paciente)
                    : null,
                'petpass_registrar' => $canPetPassRegister
                    && $ownerHasDocument
                    && filled($paciente->microchip)
                    && ! in_array($paciente->petpass_status, ['pending', 'registered', 'lost'], true)
                    ? route('clinica.pacientes.petpass.registrar', $paciente)
                    : null,
                'petpass_propietario' => $canPetPassRegister
                    && ! $ownerHasDocument
                    && filled($paciente->microchip)
                    && ! in_array($paciente->petpass_status, ['pending', 'registered', 'lost'], true)
                    && $paciente->propietario_id
                    ? route('clinica.propietarios.show', $paciente->propietario_id)
                    : null,
                // La clínica solo ve el perfil público; el carnet digital es del propietario.
                'petpass_perfil_publico' => in_array($paciente->petpass_status, ['registered', 'lost'], true)
                    && filled($paciente->petpass_public_code)
                    ? rtrim((string) config('petpass.base_url'), '/').'/p/'.$paciente->petpass_public_code
                    : null,
            ],
            'permisos' => [
                'consultas_ver' => $canVerConsultas,
                'consultas_crear' => $canCrearConsulta,
                'consultas_editar' => $canEditarConsulta,
                'consultas_eliminar' => $canEliminarConsulta,
                'vacunas_ver' => $canVerVacunas,
                'vacunas_crear' => $canCrearVacuna,
                'vacunas_editar' => $canEditarVacuna,
                'laboratorio_crear' => $canLabCreate,
                'laboratorio_eliminar' => $canLabDelete,
                'citas_crear' => $canCrearCita,
                'sala_espera_enviar' => $request->user()?->can('sala-espera.enviar') ?? false,
                'petpass_register' => $canPetPassRegister,
                'autorizacion_enviar' => $canEditarConsulta,
                'pacientes_editar' => $user?->can('pacientes.update') ?? false,
            ],
            'especie_raza_catalogo' => PacienteEspecieRazaCatalogo::payload(),
            'modo_asesora' => $modoAsesora,
            'clinicas_asesoradas_opciones' => $modoAsesora
                ? ClinicaAsesorada::query()
                    ->orderByDesc('activo')
                    ->orderBy('nombre')
                    ->get(['id', 'nombre', 'activo'])
                : [],
            'plantillas_autorizacion' => $canEditarConsulta
                && Schema::hasTable('documento_autorizacion_plantillas')
                ? DocumentoAutorizacionPlantilla::query()
                    ->where('activo', true)
                    ->orderBy('nombre')
                    ->get(['id', 'nombre', 'descripcion'])
                    ->map(fn (DocumentoAutorizacionPlantilla $p): array => [
                        'id' => $p->id,
                        'nombre' => $p->nombre,
                        'descripcion' => $p->descripcion,
                    ])
                    ->values()
                    ->all()
                : [],
        ]);
    }

    public function storeLaboratorioRapido(Request $request, Paciente $paciente): RedirectResponse
    {
        abort_unless($request->user()?->can('laboratorio.create') ?? false, 403);

        $data = $request->validate([
            'vincular_hc' => ['sometimes', 'boolean'],
            'consulta_id' => ['nullable', 'uuid', 'exists:consultas,id'],
            'origen_kind' => ['nullable', 'string', 'in:desparasitacion,antipulga,defuncion,triaje,control,cita,aplicacion,cirugia,internamiento,grooming,hotel,laboratorio'],
            'origen_id' => ['nullable', 'uuid'],
            'nombre_examen' => ['required', 'string', 'max:500'],
            'fecha' => ['required', 'date'],
            'descripcion' => ['nullable', 'string', 'max:20000'],
            'documento' => ['required', 'file', 'mimes:pdf,jpeg,jpg,png,webp', 'max:12288'],
        ]);

        $origenKind = trim((string) ($data['origen_kind'] ?? ''));
        $origenId = trim((string) ($data['origen_id'] ?? ''));
        $ligadoAFicha = $origenKind !== '' && $origenId !== '';
        if ($ligadoAFicha) {
            $this->assertOrigenDelPaciente($paciente, $origenKind, $origenId);
        }

        $vincularHc = ! $ligadoAFicha && $request->boolean('vincular_hc');

        if ($vincularHc) {
            $request->validate([
                'consulta_id' => ['required', 'uuid', 'exists:consultas,id'],
            ]);
        }

        if ($vincularHc && ! empty($data['consulta_id'])) {
            $consulta = Consulta::query()
                ->with('historiaClinica:id,paciente_id')
                ->find($data['consulta_id']);

            abort_unless(
                $consulta !== null
                && $consulta->historiaClinica !== null
                && (string) $consulta->historiaClinica->paciente_id === (string) $paciente->id,
                422,
            );
        }

        $tid = tenant_id();
        abort_unless($tid !== null, 403);

        $fecha = Carbon::parse($data['fecha']);
        $descripcion = isset($data['descripcion']) ? trim((string) $data['descripcion']) : '';

        DB::transaction(function () use ($request, $paciente, $data, $fecha, $descripcion, $tid, $vincularHc, $ligadoAFicha, $origenKind, $origenId): void {
            if ($ligadoAFicha && $origenKind === 'laboratorio') {
                $pedido = PedidoLaboratorio::query()
                    ->where('paciente_id', $paciente->id)
                    ->whereKey($origenId)
                    ->firstOrFail();
            } else {
                $consultaId = $vincularHc ? ($data['consulta_id'] ?? null) : null;
                $pedido = PedidoLaboratorio::query()->create([
                    'paciente_id' => $paciente->id,
                    'consulta_id' => $consultaId,
                    'origen_kind' => $ligadoAFicha ? $origenKind : null,
                    'origen_id' => $ligadoAFicha ? $origenId : null,
                    'veterinario_id' => Auth::id(),
                    'solicitado_at' => $fecha,
                    'estado' => PedidoLaboratorio::ESTADO_COMPLETADO,
                    'created_by_id' => Auth::id(),
                    'updated_by_id' => Auth::id(),
                ]);
            }

            $file = $request->file('documento');
            $ext = Str::lower((string) ($file->getClientOriginalExtension() ?: 'bin'));
            $safe = Str::lower(Str::random(24)).'.'.$ext;
            $baseDir = 'laboratorio/'.$tid.'/'.$pedido->id;
            $archivoPath = $file->storeAs($baseDir, $safe, 'local');
            $orden = (int) PedidoLaboratorioLinea::query()
                ->where('pedido_laboratorio_id', $pedido->id)
                ->max('orden');

            PedidoLaboratorioLinea::query()->create([
                'pedido_laboratorio_id' => $pedido->id,
                'nombre_examen' => Str::limit(trim($data['nombre_examen']), 500, ''),
                'indicaciones' => null,
                'resultado' => $descripcion !== '' ? Str::limit($descripcion, 20000, '') : null,
                'resultado_at' => $fecha,
                'resultado_archivo_path' => $archivoPath,
                'resultado_archivo_original_name' => $file->getClientOriginalName(),
                'orden' => $orden + 1,
            ]);
        });

        return redirect()
            ->route('clinica.pacientes.show', $paciente)
            ->with('success', __('laboratorio.flash.created'));
    }

    public function historialClinicoPdf(Request $request, Paciente $paciente): HttpResponse
    {
        abort_unless($request->user()?->can('pacientes.view') ?? false, 403);

        $canVerConsultas = $request->user()?->can('historias-clinicas.view') ?? false;
        $canVerVacunas = $request->user()?->can('vacunaciones.view') ?? false;
        abort_unless($canVerConsultas || $canVerVacunas, 403);

        return $this->renderHistorialClinicoPdf(
            $request,
            $paciente,
            $canVerConsultas,
            $canVerVacunas,
            true,
        );
    }

    public function publicHistorialClinicoPdf(Request $request, Paciente $paciente): HttpResponse
    {
        return $this->renderHistorialClinicoPdf($request, $paciente, true, true, false);
    }

    public function publicHistorialView(Paciente $paciente): Response
    {
        return Inertia::render(
            'public/historial-clinico',
            PublicClinicalHistoryPayload::forPaciente($paciente),
        );
    }

    private function renderHistorialClinicoPdf(
        Request $request,
        Paciente $paciente,
        bool $canVerConsultas,
        bool $canVerVacunas,
        bool $audit,
    ): HttpResponse {
        $paciente->load(['propietario:id,nombres,apellidos,razon_social']);

        $entries = HistorialClinicoPdfBuilder::make()->entriesForPaciente(
            $paciente,
            $canVerConsultas,
            $canVerVacunas,
        );

        $pdf = Pdf::loadView('pdf.historial-clinico', array_merge(
            $this->clinicPdfBranding('historial'),
            [
                'paciente' => $paciente,
                'propietarioNombre' => $this->propietarioNombreParaPdf($paciente),
                'entries' => $entries,
                'entriesCount' => $entries->count(),
            ],
        ));

        $slug = Str::slug($paciente->nombre) ?: 'paciente';
        $filename = 'historial-clinico-'.$slug.'.pdf';

        if ($audit) {
            $this->auditDownload('pacientes', (string) $paciente->getKey(), $paciente->nombre, $filename);
        }

        return $this->respondClinicPdf($request, $pdf, $filename);
    }

    public function store(PacienteRequest $request, TenantManager $tenants): RedirectResponse
    {
        $userId = Auth::id();
        $data = collect($request->validated())->except(['foto', 'clear_foto'])->all();

        $paciente = Paciente::create([
            'propietario_id' => $data['propietario_id'],
            'clinica_asesorada_id' => $this->resolveClinicaAsesoradaId($data['clinica_asesorada_id'] ?? null),
            'nombre' => $data['nombre'],
            'especie' => $data['especie'] ?? null,
            'raza' => $data['raza'] ?? null,
            'sexo' => $data['sexo'] ?? null,
            'fecha_nacimiento' => $data['fecha_nacimiento'] ?? null,
            'peso_kg' => $data['peso_kg'] ?? null,
            'microchip' => $data['microchip'] ?? null,
            'color' => $data['color'] ?? null,
            'esterilizado' => array_key_exists('esterilizado', $data) ? $data['esterilizado'] : null,
            'notas' => $data['notas'] ?? null,
            'activo' => $data['activo'],
            'created_by_id' => $userId,
            'updated_by_id' => $userId,
        ]);

        $this->applyFoto($paciente, $request, $tenants);
        \App\Support\Clinica\HistoriaClinicaCodigo::ensure($paciente);

        return back()->with('success', 'Paciente registrado correctamente.');
    }

    public function update(PacienteRequest $request, Paciente $paciente, TenantManager $tenants): RedirectResponse
    {
        $data = collect($request->validated())->except(['propietario_id', 'foto', 'clear_foto'])->all();
        $data['clinica_asesorada_id'] = $this->resolveClinicaAsesoradaId($data['clinica_asesorada_id'] ?? null);

        $paciente->update([
            ...$data,
            'updated_by_id' => Auth::id(),
        ]);

        $this->applyFoto($paciente, $request, $tenants);

        return back()->with('success', 'Paciente actualizado correctamente.');
    }

    public function destroy(Paciente $paciente): RedirectResponse
    {
        $paciente->update(['updated_by_id' => Auth::id()]);
        $paciente->delete();

        return back()->with('success', 'Paciente eliminado correctamente.');
    }

    public function bulkDestroy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['uuid'],
        ]);

        $userId = Auth::id();

        Paciente::whereIn('id', $data['ids'])->update(['updated_by_id' => $userId]);
        $count = Paciente::whereIn('id', $data['ids'])->delete();

        $msg = $count === 1
            ? '1 paciente eliminado correctamente.'
            : "{$count} pacientes eliminados correctamente.";

        return back()->with('success', $msg);
    }

    public function opciones(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q', ''));

        return response()->json([
            'data' => PacienteSearch::opcionesActivas($q),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $search = trim((string) $request->string('search', ''));
        $estado = (string) $request->string('estado', 'todos');
        if (! in_array($estado, self::ESTADO_OPTIONS, true)) {
            $estado = 'todos';
        }

        $sort = (string) $request->string('sort', '');
        $direction = strtolower((string) $request->string('direction', 'desc'));
        $sortValid = in_array($sort, self::SORTABLE_COLUMNS, true);
        $directionValid = in_array($direction, ['asc', 'desc'], true);

        $query = Paciente::query()->with(['propietario:id,nombres,apellidos,razon_social']);

        if ($sort === 'propietario') {
            $query->leftJoin('propietarios as p', 'p.id', '=', 'pacientes.propietario_id')
                ->orderByRaw(
                    'COALESCE(p.razon_social, TRIM(CONCAT(COALESCE(p.nombres,\'\'),\' \',COALESCE(p.apellidos,\'\')))) '
                    .($directionValid ? $direction : 'asc'),
                )
                ->select('pacientes.*');
        } elseif ($sortValid) {
            $query->orderBy('pacientes.'.$sort, $directionValid ? $direction : 'asc');
            $query->orderByDesc('pacientes.created_at');
        } else {
            $query->orderByDesc('pacientes.created_at');
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('pacientes.nombre', 'ILIKE', "%{$search}%")
                    ->orWhere('pacientes.especie', 'ILIKE', "%{$search}%")
                    ->orWhere('pacientes.microchip', 'ILIKE', "%{$search}%")
                    ->orWhereHas('historiaClinica', function ($qHc) use ($search) {
                        $qHc->where('codigo', 'ILIKE', "%{$search}%");
                    })
                    ->orWhereHas('propietario', function ($q2) use ($search) {
                        $q2->where('nombres', 'ILIKE', "%{$search}%")
                            ->orWhere('apellidos', 'ILIKE', "%{$search}%")
                            ->orWhere('razon_social', 'ILIKE', "%{$search}%");
                    });
            });
        }

        if ($estado === 'activo') {
            $query->where('pacientes.activo', true);
        } elseif ($estado === 'inactivo') {
            $query->where('pacientes.activo', false);
        }

        $modoAsesora = ClinicSetting::modoAsesoraActivo();
        $clinicaAsesoradaId = trim((string) $request->string('clinica_asesorada_id', ''));
        if ($modoAsesora && $clinicaAsesoradaId !== '') {
            $query->where('pacientes.clinica_asesorada_id', $clinicaAsesoradaId);
        }

        $this->applyEspecieRazaFilters($query, $request);

        $filename = 'pacientes-'.now()->format('Ymd-His').'.xlsx';
        $exporter = new PacientesXlsxExport;

        $this->auditExport('pacientes', $filename);

        return response()->streamDownload(
            function () use ($exporter, $query) {
                $exporter->streamTo($query);
            },
            $filename,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma' => 'no-cache',
            ],
        );
    }

    public function downloadImportTemplate(): StreamedResponse
    {
        $filename = 'plantilla_pacientes_'.now()->format('Y-m-d').'.xlsx';

        return response()->streamDownload(function (): void {
            (new PacientesImportTemplateXlsx)->streamTo('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function importExcel(Request $request, PacienteImportService $importService): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:10240'],
        ]);

        $uploaded = $request->file('file');
        if ($uploaded === null) {
            return response()->json([
                'ok' => false,
                'error' => 'No se recibió el archivo.',
                'imported' => 0,
                'failed' => 0,
                'skipped' => 0,
                'rows' => [],
            ], 422);
        }

        $extension = strtolower($uploaded->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'xls'], true)) {
            return response()->json([
                'ok' => false,
                'error' => 'El archivo debe ser .xlsx',
                'imported' => 0,
                'failed' => 0,
                'skipped' => 0,
                'rows' => [],
            ], 422);
        }

        $result = $importService->import($uploaded);

        return response()->json($result, ($result['ok'] ?? false) ? 200 : 422);
    }

    /**
     * Guarda o elimina la foto de la mascota en disco `public` (namespace por tenant).
     */
    private function resolveClinicaAsesoradaId(mixed $value): ?string
    {
        if (! ClinicSetting::modoAsesoraActivo()) {
            return null;
        }

        $id = is_string($value) ? trim($value) : '';

        return $id !== '' ? $id : null;
    }

    private function applyFoto(Paciente $paciente, PacienteRequest $request, TenantManager $tenants): void
    {
        $disk = Storage::disk('public');

        if (($request->validated('clear_foto') ?? false) === true) {
            if ($paciente->foto_path && $disk->exists($paciente->foto_path)) {
                $disk->delete($paciente->foto_path);
            }
            $paciente->foto_path = null;
            $paciente->save();

            return;
        }

        if (! $request->hasFile('foto')) {
            return;
        }

        $tenant = $tenants->current();
        $slug = $tenant?->slug ?? 'shared';

        $previous = $paciente->foto_path;
        $file = $request->file('foto');
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'jpg');
        $filename = Str::uuid()->toString().'.'.$extension;
        $dir = "tenants/{$slug}/pacientes";

        $disk->putFileAs($dir, $file, $filename, 'public');

        $path = "{$dir}/{$filename}";
        $paciente->foto_path = $path;
        $paciente->save();

        if ($previous && $previous !== $path && $disk->exists($previous)) {
            $disk->delete($previous);
        }

        if (in_array($paciente->petpass_status, ['registered', 'lost', 'pending'], true)) {
            try {
                app(AlmaPetHandoffClient::class)->syncAnimalPhoto($paciente->fresh() ?? $paciente);
            } catch (Throwable) {
                // No bloquear el guardado de ficha si AlmaPet no responde.
            }
        }
    }

    /**
     * Timeline JSON para el panel flotante «Ver HC» desde el modal de consulta.
     */
    public function timeline(Request $request, Paciente $paciente): JsonResponse
    {
        abort_unless($request->user()?->can('pacientes.view') ?? false, 403);

        $user = $request->user();
        $canVerConsultas = $user?->can('historias-clinicas.view') ?? false;
        $canVerVacunas = $user?->can('vacunaciones.view') ?? false;
        $canEditarVacuna = $user?->can('vacunaciones.update') ?? false;

        $paciente->load(['propietario:id,nombres,apellidos,razon_social']);

        $propietario = $paciente->propietario;
        $propietarioNombre = null;
        if ($propietario !== null) {
            $propietarioNombre = trim((string) ($propietario->razon_social ?? '')) !== ''
                ? trim((string) $propietario->razon_social)
                : trim(trim((string) ($propietario->nombres ?? '')).' '.trim((string) ($propietario->apellidos ?? '')));
            $propietarioNombre = $propietarioNombre !== '' ? $propietarioNombre : null;
        }

        return response()->json([
            'paciente' => [
                'id' => $paciente->id,
                'nombre' => $paciente->nombre,
                'propietario' => $propietarioNombre,
            ],
            'timeline' => $this->buildPacienteTimeline(
                $paciente,
                $user,
                $canVerConsultas,
                $canVerVacunas,
                $canEditarVacuna,
                (string) config('app.timezone'),
            ),
            'permisos' => [
                'consultas_ver' => $canVerConsultas,
                'vacunas_ver' => $canVerVacunas,
            ],
        ]);
    }

    /**
     * Fila completa para abrir el modal del historial (cita, cirugía, laboratorio, etc.).
     */
    public function timelineRegistro(Request $request, Paciente $paciente, string $kind, string $id): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->can('pacientes.view'), 403);

        $registro = match ($kind) {
            'cita' => $this->registroTimeline(
                $user->can('citas.view'),
                Schema::hasTable('citas'),
                Cita::query()->where('paciente_id', $paciente->id)->whereKey($id),
                ['paciente.propietario', 'veterinario:id,name', 'sede:id,nombre,codigo'],
            ),
            'cirugia' => $this->registroTimeline(
                $user->can('cirugias.view'),
                Schema::hasTable('cirugias'),
                Cirugia::query()->where('paciente_id', $paciente->id)->whereKey($id),
                ['paciente.propietario', 'consulta.historiaClinica', 'veterinario:id,name', 'sede:id,nombre,codigo'],
            ),
            'internamiento' => $this->registroTimeline(
                $user->can('hospitalizacion.view'),
                Schema::hasTable('internamientos'),
                Internamiento::query()->where('paciente_id', $paciente->id)->whereKey($id),
                ['paciente.propietario', 'consulta.historiaClinica', 'veterinario:id,name', 'sede:id,nombre,codigo'],
            ),
            'grooming' => $this->registroTimeline(
                $user->can('grooming.view'),
                Schema::hasTable('grooming_turnos'),
                GroomingTurno::query()->where('paciente_id', $paciente->id)->whereKey($id),
                [
                    'paciente.propietario',
                    'responsable:id,name',
                    'sede:id,nombre,codigo',
                    'groomingServicio',
                    'cargo',
                    'adelantoVenta:id,metodo_pago,estado,fel_estado,caja_sesion_id',
                    'adelantoVenta.cajaSesion:id,estado',
                    'adelantoVenta.pagos:id,venta_id',
                ],
            ),
            'hotel' => $this->registroTimeline(
                $user->can('hotel.view'),
                Schema::hasTable('hotel_estancias'),
                HotelEstancia::query()->where('paciente_id', $paciente->id)->whereKey($id),
                ['paciente.propietario', 'responsable:id,name', 'sede:id,nombre,codigo', 'hotelTipo:id,nombre'],
            ),
            'laboratorio' => $this->registroTimeline(
                $user->can('laboratorio.view'),
                Schema::hasTable('pedidos_laboratorio'),
                PedidoLaboratorio::query()->where('paciente_id', $paciente->id)->whereKey($id),
                ['paciente.propietario', 'consulta.historiaClinica', 'veterinario:id,name', 'sede:id,nombre,codigo', 'lineas'],
            ),
            default => abort(404),
        };

        if ($registro instanceof GroomingTurno) {
            $puedeCobrar = ($user->can('ventas.create') ?? false) && ($user->can('grooming.view') ?? false);
            foreach ($registro->datosAdelantoParaUi($puedeCobrar) as $key => $value) {
                $registro->setAttribute($key, $value);
            }
            $registro->setAttribute('puede_adelanto', $puedeCobrar && $registro->permiteAdelanto());
        }

        return response()->json(['registro' => $registro]);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  list<string>  $with
     */
    private function registroTimeline(bool $permitido, bool $tabla, $query, array $with): \Illuminate\Database\Eloquent\Model
    {
        abort_unless($permitido && $tabla, 404);

        $row = $query->firstOrFail();
        $row->load($with);

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildPacienteTimeline(
        Paciente $paciente,
        ?Authenticatable $user,
        bool $canVerConsultas,
        bool $canVerVacunas,
        bool $canEditarVacuna,
        string $tz,
    ): array {
        $timeline = [];

        if ($canVerConsultas) {
            $hc = HistoriaClinica::query()->where('paciente_id', $paciente->id)->first();
            if ($hc !== null) {
                $autorizacionListo = Schema::hasTable('documento_autorizacion_envios');
                $consultaRelations = [
                    'veterinario:id,name',
                    'examenes',
                    'terapiaLineas',
                    ...(Schema::hasTable('consulta_resultados') ? ['resultados'] : []),
                    'recetas' => fn ($q) => $q->withCount('lineas')->orderByDesc('emitida_at'),
                    'pedidosLaboratorio' => fn ($q) => $q
                        ->with(['lineas' => fn ($lq) => $lq->orderBy('orden')])
                        ->withCount('lineas')
                        ->orderByDesc('solicitado_at'),
                    'cirugias' => fn ($q) => $q->orderByDesc('programada_at'),
                    'internamientos' => fn ($q) => $q->orderByDesc('ingreso_at'),
                    'cargos' => fn ($q) => $q
                        ->whereNotNull('venta_id')
                        ->with([
                            'venta:id,numero,total,tipo_comprobante_sunat,fel_document_id,estado',
                            'venta.felDocument:id,url_pdf,enlace_consulta,numero_completo',
                        ]),
                ];
                if ($autorizacionListo) {
                    $consultaRelations[] = 'documentosAutorizacion';
                }
                $planListo = Schema::hasTable('consulta_planes_tratamiento');
                if ($planListo) {
                    $consultaRelations[] = 'planTratamiento.lineas';
                    $consultaRelations[] = 'planTratamiento.seguimientos.creadoPor:id,name';
                }

                $consultas = $hc->consultas()
                    ->with($consultaRelations)
                    ->orderByDesc('atendido_at')
                    ->limit(200)
                    ->get();
                foreach ($consultas as $c) {
                    $at = $c->atendido_at;
                    $timeline[] = [
                        'kind' => 'consulta',
                        'id' => $c->id,
                        'ocurrido_at' => $at->toIso8601String(),
                        'abierta_at' => $c->created_at?->toIso8601String(),
                        'titulo' => Str::limit(trim((string) ($c->motivo ?? '')), 120) ?: '—',
                        'cerrada' => $c->cerrada_at !== null,
                        'veterinario' => trim((string) ($c->medico_tratante ?? '')) !== ''
                            ? trim((string) $c->medico_tratante)
                            : $c->veterinario?->name,
                        'historia_url' => route('clinica.historias-clinicas', [
                            'editar_consulta' => $c->id,
                            'atendido_desde' => $at->copy()->startOfMonth()->toDateString(),
                            'atendido_hasta' => $at->copy()->endOfMonth()->toDateString(),
                        ]),
                        'form_url' => route('clinica.historias-clinicas.consultas.form', $c),
                        'pdf_url' => route('clinica.historias-clinicas.consultas.pdf', $c),
                        'whatsapp_url' => route('clinica.historias-clinicas.consultas.whatsapp', $c),
                        'cobro' => $this->timelineCobroPayload($user, $c->cargos),
                        'detalle' => [
                            'peso_kg' => $c->peso_kg !== null && trim((string) $c->peso_kg) !== '' ? trim((string) $c->peso_kg) : null,
                            'temperatura_c' => $c->temperatura_c !== null && trim((string) $c->temperatura_c) !== '' ? trim((string) $c->temperatura_c) : null,
                            'fc_lpm' => $c->fc_lpm,
                            'fr_rpm' => $c->fr_rpm,
                            'subjetivo' => $this->timelineTextPreview($c->subjetivo, 800),
                            'objetivo' => $this->timelineTextPreview($c->objetivo, 800),
                            'analisis' => $this->timelineTextPreview($c->analisis, 800),
                            'plan' => $this->timelineTextPreview(
                                $c->terapiaLineas
                                    ->sortBy('orden')
                                    ->map(function ($linea): string {
                                        $nombre = trim((string) ($linea->farmaco_nombre ?? ''));
                                        $dosis = trim((string) ($linea->dosis_volumen ?? ''));
                                        if ($nombre === '') {
                                            return '';
                                        }

                                        return $dosis !== '' ? $nombre.' — '.$dosis : $nombre;
                                    })
                                    ->filter()
                                    ->implode("\n") ?: $c->plan,
                                800,
                            ),
                            'examenes' => $c->examenes
                                ->sortBy('orden')
                                ->pluck('nombre')
                                ->filter(fn ($n) => trim((string) $n) !== '')
                                ->values()
                                ->all(),
                            'resultados' => $c->relationLoaded('resultados')
                                ? $c->resultados
                                    ->sortBy('orden')
                                    ->map(fn ($resultado): array => [
                                        'id' => $resultado->id,
                                        'original_name' => $resultado->original_name,
                                        'mime' => $resultado->mime,
                                        'url' => $resultado->url,
                                    ])
                                    ->values()
                                    ->all()
                                : [],
                            'motivo' => $this->timelineTextPreview($c->motivo, 800),
                            'anotaciones' => $this->timelineTextPreview($c->anotaciones ?? null, 800),
                            'medico_tratante' => trim((string) ($c->medico_tratante ?? '')) !== ''
                                ? trim((string) $c->medico_tratante)
                                : null,
                            'plan_medicacion' => $planListo ? $this->timelinePlanPayload($c, $tz) : null,
                            'vinculos' => [
                                'recetas' => $this->timelineRecetasVinculo($user, $c->recetas, $tz),
                                'laboratorio' => $this->timelineLaboratorioVinculo($user, $c->pedidosLaboratorio, $tz),
                                'cirugias' => $this->timelineCirugiasVinculo($user, $c->cirugias, $tz),
                                'internamientos' => $this->timelineInternamientosVinculo($user, $c->internamientos, $tz),
                                'documentos_autorizacion' => $autorizacionListo
                                    ? $c->documentosAutorizacion
                                        ->filter(fn ($d) => $d->estado === DocumentoAutorizacionEnvio::ESTADO_FIRMADO)
                                        ->values()
                                        ->map(fn (DocumentoAutorizacionEnvio $d): array => [
                                            'id' => $d->id,
                                            'nombre_examen' => $d->titulo,
                                            'resultado_at' => $d->firmado_at?->toIso8601String(),
                                            'resultado_archivo_url' => $d->pdfUrl(),
                                            'resultado_archivo_original_name' => $d->titulo.'.pdf',
                                            'archivo_kind' => 'pdf',
                                        ])
                                        ->all()
                                    : [],
                            ],
                        ],
                    ];
                }
            }
        }

        if ($canVerVacunas) {
            $vacunas = VacunaAplicada::query()
                ->where('paciente_id', $paciente->id)
                ->with([
                    'paciente.propietario:id,nombres,apellidos,razon_social',
                    'veterinario:id,name',
                    'sede:id,nombre,codigo',
                    'consulta:id,atendido_at,cerrada_at',
                    'producto:id,nombre,sku',
                    'servicioClinico:id,nombre,precio_lista',
                    'cargos' => fn ($q) => $q
                        ->whereNotNull('venta_id')
                        ->with([
                            'venta:id,numero,total,tipo_comprobante_sunat,fel_document_id,estado',
                            'venta.felDocument:id,url_pdf,enlace_consulta,numero_completo',
                        ]),
                ])
                ->orderByDesc('aplicada_at')
                ->limit(200)
                ->get();
            foreach ($vacunas as $v) {
                $ap = $v->aplicada_at;
                $desde = $ap->copy()->startOfMonth()->toDateString();
                $hasta = $ap->copy()->endOfMonth()->toDateString();
                $vacunacionesParams = [
                    'aplicada_desde' => $desde,
                    'aplicada_hasta' => $hasta,
                ];
                if ($canEditarVacuna) {
                    $vacunacionesParams['editar_vacuna_aplicada'] = $v->id;
                }
                $timeline[] = [
                    'kind' => 'aplicacion',
                    'id' => $v->id,
                    'ocurrido_at' => $v->aplicada_at->toIso8601String(),
                    'titulo' => $v->nombre_vacuna,
                    'categoria' => $v->categoria_registro,
                    'consulta_id' => $v->consulta_id,
                    'veterinario' => $v->veterinario?->name,
                    'vacunaciones_url' => route('clinica.vacunaciones.index', $vacunacionesParams),
                    'pdf_url' => route('clinica.vacunaciones.aplicacion-pdf', $v),
                    'can_edit' => $canEditarVacuna,
                    'acciones' => $this->timelineAcciones(
                        $paciente,
                        'aplicacion',
                        (string) $v->id,
                        'la vacunación',
                        (string) $v->nombre_vacuna,
                        $v->veterinario?->name,
                        $v->aplicada_at->toIso8601String(),
                    ),
                    'cobro' => $this->timelineCobroPayload($user, $v->cargos),
                    'registro' => [
                        'id' => $v->id,
                        'paciente_id' => $v->paciente_id,
                        'consulta_id' => $v->consulta_id,
                        'producto_id' => $v->producto_id,
                        'servicio_clinico_id' => $v->servicio_clinico_id,
                        'nombre_vacuna' => $v->nombre_vacuna,
                        'categoria_registro' => $v->categoria_registro,
                        'esquema_antigenos' => $v->esquema_antigenos,
                        'fecha_proxima_sugerida' => $v->fecha_proxima_sugerida?->toDateString(),
                        'aplicada_at' => $v->aplicada_at?->toIso8601String(),
                        'numero_dosis' => $v->numero_dosis,
                        'lote' => $v->lote,
                        'notas' => $v->notas,
                        'veterinario_id' => $v->veterinario_id,
                        'sede_id' => $v->sede_id,
                        'created_at' => $v->created_at?->toIso8601String(),
                        'updated_at' => $v->updated_at?->toIso8601String(),
                        'paciente' => $v->paciente,
                        'producto' => $v->producto,
                        'servicio_clinico' => $v->servicioClinico,
                        'veterinario' => $v->veterinario,
                        'sede' => $v->sede,
                        'consulta' => $v->consulta,
                    ],
                    'detalle' => [
                        'producto_nombre' => $v->producto?->nombre,
                        'producto_sku' => $v->producto?->sku,
                        'lote' => $v->lote !== null && trim((string) $v->lote) !== '' ? trim((string) $v->lote) : null,
                        'numero_dosis' => $v->numero_dosis,
                        'fecha_proxima_sugerida' => $v->fecha_proxima_sugerida?->toDateString(),
                        'esquema_antigenos' => $this->timelineTextPreview($v->esquema_antigenos, 600),
                        'notas' => $this->timelineTextPreview($v->notas, 600),
                    ],
                ];
            }
        }

        $this->appendControles($timeline, $paciente, $user);
        $this->appendDesparasitaciones($timeline, $paciente, $user);
        $this->appendAntipulgas($timeline, $paciente, $user);
        $this->appendDefunciones($timeline, $paciente, $user);
        $this->appendTriajes($timeline, $paciente, $user);
        $this->appendStandaloneTimelineEvents($timeline, $paciente, $user, $tz);
        $this->appendRecetasTimeline($timeline, $paciente, $user);
        $this->pegarArchivosEnFicha($timeline, $paciente, $tz);

        usort($timeline, fn (array $a, array $b): int => strcmp((string) $b['ocurrido_at'], (string) $a['ocurrido_at']));

        return $timeline;
    }

    /**
     * Fichas de desparasitación. El clic del historial abre esa vista.
     *
     * @param  list<array<string, mixed>>  $timeline
     */
    /**
     * Fichas de control. El clic del historial abre esa vista.
     *
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendControles(array &$timeline, Paciente $paciente, mixed $user): void
    {
        if (! $user instanceof User || ! Schema::hasTable('controles')) {
            return;
        }

        $canVer = $user->can('historias-clinicas.view')
            || $user->can('historias-clinicas.update')
            || $user->can('vacunaciones.view')
            || $user->can('vacunaciones.update')
            || $user->can('historias-clinicas.create')
            || $user->can('vacunaciones.create');
        if (! $canVer) {
            return;
        }

        $rows = ControlClinico::query()
            ->where('paciente_id', $paciente->id)
            ->with('veterinario:id,name')
            ->orderByDesc('atendido_at')
            ->limit(200)
            ->get();

        foreach ($rows as $row) {
            $diagnosticos = is_array($row->diagnosticos) ? $row->diagnosticos : [];
            $primero = $diagnosticos[0] ?? null;
            $corto = trim(implode(' · ', array_filter([
                is_string($row->motivo) && $row->motivo !== '' && $row->motivo !== 'Control' ? $row->motivo : null,
                is_string($primero) ? $primero : null,
            ])));

            $timeline[] = [
                'kind' => 'control',
                'id' => $row->id,
                'ocurrido_at' => $row->atendido_at->toIso8601String(),
                'titulo' => 'Control',
                'estado' => 'registrada',
                'href' => route('clinica.pacientes.controles.edit', [$paciente, $row]),
                'detalle_corto' => $corto !== '' ? $corto : null,
                'resumen' => HistorialTimelineResumen::control($row),
                'veterinario' => $row->veterinario?->name,
                'acciones' => $this->timelineAcciones(
                    $paciente,
                    'control',
                    (string) $row->id,
                    'el control',
                    'Control',
                    $row->veterinario?->name,
                    $row->atendido_at->toIso8601String(),
                ),
            ];
        }
    }

    private function appendDesparasitaciones(array &$timeline, Paciente $paciente, mixed $user): void
    {
        if (! $user instanceof User || ! Schema::hasTable('desparasitaciones')) {
            return;
        }

        $canVer = $user->can('historias-clinicas.view')
            || $user->can('historias-clinicas.update')
            || $user->can('vacunaciones.view')
            || $user->can('vacunaciones.update')
            || $user->can('historias-clinicas.create')
            || $user->can('vacunaciones.create');
        if (! $canVer) {
            return;
        }

        $rows = Desparasitacion::query()
            ->where('paciente_id', $paciente->id)
            ->with('veterinario:id,name')
            ->orderByDesc('atendido_at')
            ->limit(200)
            ->get();

        foreach ($rows as $row) {
            $aplicados = is_array($row->aplicados) ? $row->aplicados : [];
            $primero = $aplicados[0]['nombre'] ?? null;
            $proxima = $aplicados[0]['proxima_at'] ?? null;
            $corto = trim(implode(' · ', array_filter([
                is_string($primero) ? $primero : null,
                is_string($proxima) && $proxima !== '' ? 'Próxima '.$proxima : null,
            ])));

            $timeline[] = [
                'kind' => 'desparasitacion',
                'id' => $row->id,
                'ocurrido_at' => $row->atendido_at->toIso8601String(),
                'titulo' => 'Desparasitación',
                'estado' => 'registrada',
                'href' => route('clinica.pacientes.desparasitaciones.edit', [$paciente, $row]),
                'detalle_corto' => $corto !== '' ? $corto : null,
                'resumen' => HistorialTimelineResumen::antiparasitario($row),
                'veterinario' => $row->veterinario?->name,
                'acciones' => $this->timelineAcciones(
                    $paciente,
                    'desparasitacion',
                    (string) $row->id,
                    'la desparasitación',
                    'Desparasitación',
                    $row->veterinario?->name,
                    $row->atendido_at->toIso8601String(),
                ),
            ];
        }
    }

    /**
     * Fichas de antipulgas. El clic del historial abre esa vista.
     *
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendAntipulgas(array &$timeline, Paciente $paciente, mixed $user): void
    {
        if (! $user instanceof User || ! Schema::hasTable('antipulgas')) {
            return;
        }

        $canVer = $user->can('historias-clinicas.view')
            || $user->can('historias-clinicas.update')
            || $user->can('vacunaciones.view')
            || $user->can('vacunaciones.update')
            || $user->can('historias-clinicas.create')
            || $user->can('vacunaciones.create');
        if (! $canVer) {
            return;
        }

        $rows = Antipulga::query()
            ->where('paciente_id', $paciente->id)
            ->with('veterinario:id,name')
            ->orderByDesc('atendido_at')
            ->limit(200)
            ->get();

        foreach ($rows as $row) {
            $aplicados = is_array($row->aplicados) ? $row->aplicados : [];
            $primero = $aplicados[0]['nombre'] ?? null;
            $proxima = $aplicados[0]['proxima_at'] ?? null;
            $corto = trim(implode(' · ', array_filter([
                is_string($primero) ? $primero : null,
                is_string($proxima) && $proxima !== '' ? 'Próxima '.$proxima : null,
            ])));

            $timeline[] = [
                'kind' => 'antipulga',
                'id' => $row->id,
                'ocurrido_at' => $row->atendido_at->toIso8601String(),
                'titulo' => 'Antipulgas',
                'estado' => 'registrada',
                'href' => route('clinica.pacientes.antipulgas.edit', [$paciente, $row]),
                'detalle_corto' => $corto !== '' ? $corto : null,
                'resumen' => HistorialTimelineResumen::antiparasitario($row),
                'veterinario' => $row->veterinario?->name,
                'acciones' => $this->timelineAcciones(
                    $paciente,
                    'antipulga',
                    (string) $row->id,
                    'el registro de antipulgas',
                    'Antipulgas',
                    $row->veterinario?->name,
                    $row->atendido_at->toIso8601String(),
                ),
            ];
        }
    }

    /**
     * Certificados de defunción. El clic del historial abre esa ficha.
     *
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendDefunciones(array &$timeline, Paciente $paciente, mixed $user): void
    {
        if (! $user instanceof User || ! Schema::hasTable('defunciones')) {
            return;
        }

        $canVer = $user->can('historias-clinicas.view')
            || $user->can('historias-clinicas.update')
            || $user->can('vacunaciones.view')
            || $user->can('vacunaciones.update')
            || $user->can('historias-clinicas.create')
            || $user->can('vacunaciones.create');
        if (! $canVer) {
            return;
        }

        $rows = Defuncion::query()
            ->where('paciente_id', $paciente->id)
            ->with('veterinario:id,name')
            ->orderByDesc('ocurrido_at')
            ->limit(50)
            ->get();

        $enviosPorDefuncion = collect();
        if ($rows->isNotEmpty() && Schema::hasColumn('documento_autorizacion_envios', 'defuncion_id')) {
            $enviosPorDefuncion = DocumentoAutorizacionEnvio::query()
                ->whereIn('defuncion_id', $rows->pluck('id'))
                ->orderByDesc('created_at')
                ->get()
                ->groupBy('defuncion_id');
        }

        foreach ($rows as $row) {
            $envios = $enviosPorDefuncion->get($row->id, collect());
            $firmada = $envios->contains(fn (DocumentoAutorizacionEnvio $envio): bool => $envio->estado === DocumentoAutorizacionEnvio::ESTADO_FIRMADO);
            $pendiente = $envios->contains(fn (DocumentoAutorizacionEnvio $envio): bool => $envio->estado === DocumentoAutorizacionEnvio::ESTADO_PENDIENTE);
            $corto = trim(implode(' · ', array_filter([
                $row->motivo,
                $row->sitio,
            ])));

            $timeline[] = [
                'kind' => 'defuncion',
                'id' => $row->id,
                'ocurrido_at' => $row->ocurrido_at->toIso8601String(),
                'titulo' => 'Defunción',
                'estado' => $firmada ? 'firmada' : ($pendiente ? 'pendiente' : 'registrada'),
                'href' => route('clinica.pacientes.defunciones.edit', [$paciente, $row]),
                'detalle_corto' => $corto !== '' ? $corto : null,
                'resumen' => HistorialTimelineResumen::defuncion($row),
                'veterinario' => $row->veterinario?->name,
                'acciones' => $this->timelineAcciones(
                    $paciente,
                    'defuncion',
                    (string) $row->id,
                    'el certificado de defunción',
                    'Defunción',
                    $row->veterinario?->name,
                    $row->ocurrido_at->toIso8601String(),
                ),
            ];
        }
    }

    /**
     * Triajes. El clic del historial abre esa ficha.
     *
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendTriajes(array &$timeline, Paciente $paciente, mixed $user): void
    {
        if (! $user instanceof User || ! Schema::hasTable('triajes')) {
            return;
        }

        $canVer = $user->can('historias-clinicas.view')
            || $user->can('historias-clinicas.update')
            || $user->can('vacunaciones.view')
            || $user->can('vacunaciones.update')
            || $user->can('historias-clinicas.create')
            || $user->can('vacunaciones.create');
        if (! $canVer) {
            return;
        }

        $rows = Triaje::query()
            ->where('paciente_id', $paciente->id)
            ->with('veterinario:id,name')
            ->orderByDesc('atendido_at')
            ->limit(200)
            ->get();

        foreach ($rows as $row) {
            $hallazgos = is_array($row->hallazgos) ? $row->hallazgos : [];

            $timeline[] = [
                'kind' => 'triaje',
                'id' => $row->id,
                'ocurrido_at' => $row->atendido_at->toIso8601String(),
                'titulo' => 'Triaje',
                'estado' => 'registrada',
                'href' => route('clinica.pacientes.triajes.edit', [$paciente, $row]),
                'detalle_corto' => TriajeCatalogo::resumen($hallazgos),
                'resumen' => HistorialTimelineResumen::triaje(
                    $hallazgos,
                    is_array($row->recomendaciones) ? $row->recomendaciones : [],
                    $row,
                ),
                'veterinario' => $row->veterinario?->name,
                'acciones' => $this->timelineAcciones(
                    $paciente,
                    'triaje',
                    (string) $row->id,
                    'el triaje',
                    'Triaje',
                    $row->veterinario?->name,
                    $row->atendido_at->toIso8601String(),
                ),
            ];
        }
    }

    /**
     * Eventos sueltos (sin consulta) + servicios. Lo que ya está dentro de una consulta no se duplica.
     *
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendStandaloneTimelineEvents(
        array &$timeline,
        Paciente $paciente,
        ?Authenticatable $user,
        string $tz,
    ): void {
        if ($user === null) {
            return;
        }

        try {
            $this->appendStandaloneTimelineEventsUnsafe($timeline, $paciente, $user, $tz);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendStandaloneTimelineEventsUnsafe(
        array &$timeline,
        Paciente $paciente,
        Authenticatable $user,
        string $tz,
    ): void {

        $tenant = app(TenantManager::class)->current()?->tenant;

        if (($user->can('laboratorio.view') ?? false) && TenantModuleAccess::isEnabled($tenant, 'laboratorio')) {
            $pedidos = PedidoLaboratorio::query()
                ->where('paciente_id', $paciente->id)
                ->whereNull('consulta_id')
                ->when(
                    Schema::hasColumn('pedidos_laboratorio', 'origen_id'),
                    fn ($q) => $q->whereNull('origen_id'),
                )
                ->where('estado', '!=', PedidoLaboratorio::ESTADO_CANCELADO)
                ->with([
                    'lineas' => fn ($q) => $q->orderBy('orden'),
                    'veterinario:id,name',
                ])
                ->withCount('lineas')
                ->orderByDesc('solicitado_at')
                ->limit(100)
                ->get();
            foreach ($pedidos as $p) {
                $at = $p->solicitado_at;
                if ($at === null) {
                    continue;
                }
                $evento = $this->timelineEventPayload(
                    $paciente,
                    'laboratorio',
                    (string) $p->id,
                    $at->toIso8601String(),
                    $p->laboratorio_destino
                        ? Str::limit(trim((string) $p->laboratorio_destino), 120)
                        : 'Laboratorio',
                    (string) $p->estado,
                    $this->pedidoLaboratorioHistorialUrl($user, $p, $tz),
                    $p->lineas_count > 0 ? ((int) $p->lineas_count).' examen(es)' : null,
                );
                $evento['resumen'] = HistorialTimelineResumen::laboratorio($p);
                $evento['veterinario'] = $p->veterinario?->name;
                $archivos = [];
                foreach ($p->lineas as $linea) {
                    if ($linea->resultado_archivo_url === null) {
                        continue;
                    }
                    $archivos[] = [
                        'id' => $linea->id,
                        'nombre_examen' => $linea->nombre_examen,
                        'resultado' => $linea->resultado !== null && trim((string) $linea->resultado) !== ''
                            ? trim((string) $linea->resultado)
                            : null,
                        'resultado_at' => $linea->resultado_at?->timezone($tz)->toDateString(),
                        'resultado_archivo_url' => $linea->resultado_archivo_url,
                        'resultado_archivo_original_name' => $linea->resultado_archivo_original_name,
                        'archivo_kind' => $this->resultadoArchivoKind(
                            $linea->resultado_archivo_original_name,
                            $linea->resultado_archivo_path,
                        ),
                    ];
                }
                if ($archivos !== []) {
                    $evento['archivos'] = $archivos;
                }
                $timeline[] = $evento;
            }
        }

        if (($user->can('cirugias.view') ?? false) && TenantModuleAccess::isEnabled($tenant, 'cirugias')) {
            $cirugias = Cirugia::query()
                ->where('paciente_id', $paciente->id)
                ->whereNull('consulta_id')
                ->where('estado', '!=', Cirugia::ESTADO_CANCELADA)
                ->with('veterinario:id,name')
                ->orderByDesc('programada_at')
                ->limit(100)
                ->get();
            foreach ($cirugias as $c) {
                $evento = $this->timelineEventPayload(
                    $paciente,
                    'cirugia',
                    (string) $c->id,
                    $c->programada_at->toIso8601String(),
                    Str::limit(trim((string) $c->nombre_procedimiento), 120) ?: 'Cirugía',
                    (string) $c->estado,
                    $this->cirugiaHistorialUrl($user, $c, $tz),
                    $this->timelineTextPreview($c->observaciones, 160),
                );
                $evento['resumen'] = HistorialTimelineResumen::cirugia($c);
                $evento['veterinario'] = $c->veterinario?->name;
                $timeline[] = $evento;
            }
        }

        if (($user->can('hospitalizacion.view') ?? false) && TenantModuleAccess::isEnabled($tenant, 'hospitalizacion')) {
            $internamientos = Internamiento::query()
                ->where('paciente_id', $paciente->id)
                ->whereNull('consulta_id')
                ->where('estado', '!=', Internamiento::ESTADO_CANCELADO)
                ->with('veterinario:id,name')
                ->orderByDesc('ingreso_at')
                ->limit(100)
                ->get();
            foreach ($internamientos as $i) {
                $evento = $this->timelineEventPayload(
                    $paciente,
                    'internamiento',
                    (string) $i->id,
                    $i->ingreso_at->toIso8601String(),
                    Str::limit(trim((string) $i->motivo_ingreso), 120) ?: 'Hospitalización',
                    (string) $i->estado,
                    $this->internamientoHistorialUrl($user, $i, $tz),
                    $this->timelineTextPreview($i->ubicacion, 120),
                );
                $evento['resumen'] = HistorialTimelineResumen::internamiento($i, $tz);
                $evento['veterinario'] = $i->veterinario?->name;
                $timeline[] = $evento;
            }
        }

        if (
            Schema::hasTable('grooming_turnos')
            && ($user->can('grooming.view') ?? false)
            && TenantModuleAccess::isEnabled($tenant, 'grooming')
        ) {
            $turnos = GroomingTurno::query()
                ->where('paciente_id', $paciente->id)
                ->whereNotIn('estado', [GroomingTurno::ESTADO_CANCELADA, GroomingTurno::ESTADO_NO_ASISTIO])
                ->with(['groomingServicio', 'responsable:id,name'])
                ->orderByDesc('inicio_at')
                ->limit(100)
                ->get();
            foreach ($turnos as $t) {
                if ($t->inicio_at === null) {
                    continue;
                }
                $titulo = trim((string) $t->servicio_label);
                $evento = $this->timelineEventPayload(
                    $paciente,
                    'grooming',
                    (string) $t->id,
                    $t->inicio_at->toIso8601String(),
                    $titulo !== '' ? Str::limit($titulo, 120) : 'Grooming',
                    (string) $t->estado,
                    route('servicios.grooming', ['editar_grooming_turno' => $t->id]),
                    $this->timelineTextPreview($t->notas, 160),
                );
                $evento['resumen'] = HistorialTimelineResumen::grooming($t);
                $evento['veterinario'] = $t->responsable?->name;
                $timeline[] = $evento;
            }
        }

        if (
            Schema::hasTable('hotel_estancias')
            && ($user->can('hotel.view') ?? false)
            && TenantModuleAccess::isEnabled($tenant, 'hotel')
        ) {
            $estancias = HotelEstancia::query()
                ->where('paciente_id', $paciente->id)
                ->whereNotIn('estado', [HotelEstancia::ESTADO_CANCELADA, HotelEstancia::ESTADO_NO_PRESENTO])
                ->with('responsable:id,name')
                ->orderByDesc('ingreso_at')
                ->limit(100)
                ->get();
            foreach ($estancias as $e) {
                if ($e->ingreso_at === null) {
                    continue;
                }
                $titulo = trim((string) ($e->tipo_detalle ?: $e->tipo_estancia));
                $evento = $this->timelineEventPayload(
                    $paciente,
                    'hotel',
                    (string) $e->id,
                    $e->ingreso_at->toIso8601String(),
                    $titulo !== '' ? Str::limit($titulo, 120) : 'Hotel',
                    (string) $e->estado,
                    route('servicios.hotel', ['editar_hotel_estancia' => $e->id]),
                    $this->timelineTextPreview($e->notas, 160),
                );
                $evento['resumen'] = HistorialTimelineResumen::hotel($e, $tz);
                $evento['veterinario'] = $e->responsable?->name;
                $timeline[] = $evento;
            }
        }

        if (
            Schema::hasTable('citas')
            && ($user->can('citas.view') ?? false)
            && TenantModuleAccess::isEnabled($tenant, 'citas')
        ) {
            $citas = Cita::query()
                ->where('paciente_id', $paciente->id)
                ->with('veterinario:id,name')
                ->orderByDesc('inicio_at')
                ->limit(100)
                ->get();
            foreach ($citas as $cita) {
                if ($cita->inicio_at === null) {
                    continue;
                }
                $titulo = trim((string) ($cita->motivo ?? ''));
                $evento = $this->timelineEventPayload(
                    $paciente,
                    'cita',
                    (string) $cita->id,
                    $cita->inicio_at->toIso8601String(),
                    $titulo !== '' ? Str::limit($titulo, 120) : 'Cita',
                    (string) $cita->estado,
                    route('clinica.citas.index', ['editar_cita' => $cita->id]),
                    $this->timelineTextPreview($cita->notas, 160),
                );
                $evento['resumen'] = HistorialTimelineResumen::cita($cita);
                $evento['veterinario'] = $cita->veterinario?->name;
                $timeline[] = $evento;
            }
        }
    }

    /**
     * @return array{
     *     kind: string,
     *     id: string,
     *     ocurrido_at: string,
     *     titulo: string,
     *     estado: string,
     *     href: string,
     *     detalle_corto: ?string,
     *     detalle_url: string
     * }
     */
    private function timelineEventPayload(
        Paciente $paciente,
        string $kind,
        string $id,
        string $ocurridoAt,
        string $titulo,
        string $estado,
        string $href,
        ?string $detalleCorto,
    ): array {
        return [
            'kind' => $kind,
            'id' => $id,
            'ocurrido_at' => $ocurridoAt,
            'titulo' => $titulo,
            'estado' => $estado,
            'href' => $href,
            'detalle_corto' => $detalleCorto,
            'detalle_url' => route('clinica.pacientes.timeline.registro', [
                'paciente' => $paciente,
                'kind' => $kind,
                'id' => $id,
            ]),
            'acciones' => $this->timelineAcciones(
                $paciente,
                $kind,
                $id,
                $this->timelineDocumentoLabel($kind),
                $titulo,
                null,
                $ocurridoAt,
            ),
        ];
    }

    private function timelineDocumentoLabel(string $kind): string
    {
        return match ($kind) {
            'cita' => 'la cita',
            'cirugia' => 'la cirugía',
            'internamiento' => 'la hospitalización',
            'grooming' => 'el servicio de grooming',
            'hotel' => 'la estancia de hotel',
            'laboratorio' => 'el examen de laboratorio',
            'control' => 'el control',
            default => 'el registro clínico',
        };
    }

    /**
     * @return array{whatsapp_url: ?string, share_label: string, eliminar_url: ?string, autorizacion_url: ?string}
     */
    private function timelineAcciones(
        Paciente $paciente,
        string $kind,
        string $id,
        string $documento,
        string $titulo,
        ?string $veterinario,
        string $ocurridoAt,
    ): array {
        $actor = auth()->user();
        $user = $actor instanceof User ? $actor : null;
        $canShare = $user !== null && ($user->can('historias-clinicas.view') || $user->can('vacunaciones.view'));
        $canAuth = $user !== null && ($user->can('historias-clinicas.update') || $user->can('vacunaciones.update'));

        $whatsapp = null;
        if ($canShare) {
            $whatsapp = route('clinica.pacientes.historial-clinico-whatsapp', $paciente)
                .'?documento='.rawurlencode($documento);
        }

        $eliminar = $this->timelineEliminarUrl($paciente, $kind, $id, $user);
        $autorizacion = null;
        if ($canAuth && Schema::hasTable('documento_autorizacion_envios')) {
            if ($kind === 'defuncion') {
                $autorizacion = route('clinica.pacientes.defunciones.autorizacion', [$paciente, $id]);
            } else {
                $autorizacion = route('clinica.pacientes.autorizacion', $paciente).'?'.http_build_query([
                    'motivo' => $titulo,
                    'fecha' => $ocurridoAt,
                    'veterinario' => $veterinario ?? '',
                ]);
            }
        }

        return [
            'whatsapp_url' => $whatsapp,
            'share_label' => $documento,
            'eliminar_url' => $eliminar,
            'autorizacion_url' => $autorizacion,
        ];
    }

    private function timelineEliminarUrl(Paciente $paciente, string $kind, string $id, ?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $nuevo = in_array($kind, ['desparasitacion', 'antipulga', 'triaje', 'defuncion', 'control'], true);
        if ($nuevo && ($user->can('historias-clinicas.delete') || $user->can('vacunaciones.delete'))) {
            return route('clinica.pacientes.historial.eliminar', [
                'paciente' => $paciente,
                'kind' => $kind,
                'id' => $id,
            ]);
        }

        return match (true) {
            $kind === 'cita' && $user->can('citas.delete') => route('clinica.citas.destroy', ['cita' => $id]),
            $kind === 'aplicacion' && $user->can('vacunaciones.delete') => route('clinica.vacunaciones.destroy', ['vacuna_aplicada' => $id]),
            $kind === 'cirugia' && $user->can('cirugias.delete') => route('clinica.cirugias.destroy', ['cirugia' => $id]),
            $kind === 'internamiento' && $user->can('hospitalizacion.delete') => route('clinica.hospitalizacion.destroy', ['internamiento' => $id]),
            $kind === 'grooming' && $user->can('grooming.delete') => route('servicios.grooming.destroy', ['grooming_turno' => $id]),
            $kind === 'hotel' && $user->can('hotel.delete') => route('servicios.hotel.destroy', ['hotel_estancia' => $id]),
            $kind === 'laboratorio' && $user->can('laboratorio.delete') => route('clinica.laboratorio.destroy', ['pedido_laboratorio' => $id]),
            default => null,
        };
    }

    /**
     * Ventas cobradas desde precuenta(s) vinculadas a la fila del timeline.
     *
     * @param  Collection<int, ConsultaCargo>|iterable<int, ConsultaCargo>  $cargos
     * @return array{
     *     estado: 'cobrado',
     *     ventas: list<array{
     *         id: string,
     *         numero: string,
     *         total: string,
     *         tipo_comprobante_sunat: int,
     *         show_url: string|null,
     *         ticket_url: string|null,
     *         fel_pdf_url: string|null,
     *         fel_numero: string|null
     *     }>
     * }|null
     */
    private function timelineCobroPayload(?Authenticatable $user, $cargos): ?array
    {
        $canViewVentas = $user !== null && $user->can('ventas.view');
        $ventasById = [];

        foreach ($cargos as $cargo) {
            /** @var ConsultaCargo $cargo */
            $venta = $cargo->venta;
            if ($venta === null || $venta->estado === Venta::ESTADO_ANULADO) {
                continue;
            }
            if (isset($ventasById[$venta->id])) {
                continue;
            }

            $tipo = $venta->tipo_comprobante_sunat;
            $fel = $venta->relationLoaded('felDocument') ? $venta->felDocument : null;

            $ventasById[$venta->id] = [
                'id' => $venta->id,
                'numero' => (string) $venta->numero,
                'total' => (string) $venta->total,
                'tipo_comprobante_sunat' => $tipo !== null ? (int) $tipo : FelSerie::TIPO_TICKET,
                'show_url' => $canViewVentas ? route('caja.ventas.show', $venta) : null,
                'ticket_url' => $canViewVentas ? route('caja.ventas.ticket', $venta) : null,
                'fel_pdf_url' => $canViewVentas && filled($fel?->url_pdf) ? (string) $fel->url_pdf : null,
                'fel_numero' => filled($fel?->numero_completo) ? (string) $fel->numero_completo : null,
            ];
        }

        if ($ventasById === []) {
            return null;
        }

        return [
            'estado' => 'cobrado',
            'ventas' => array_values($ventasById),
        ];
    }

    /**
     * @param  Collection<int, Receta>  $recetas
     * @return list<array{id: string, estado: string, lineas_count: int, url: string, pdf_url: string}>
     */
    private function timelineRecetasVinculo(?Authenticatable $user, $recetas, string $tz): array
    {
        if ($user === null || ! $user->can('recetas.view')) {
            return [];
        }

        $out = [];
        foreach ($recetas as $r) {
            $out[] = [
                'id' => $r->id,
                'estado' => $r->estado,
                'lineas_count' => (int) ($r->lineas_count ?? 0),
                'url' => $this->recetaHistorialUrl($user, $r, $tz),
                'pdf_url' => route('clinica.recetas.pdf', $r),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $timeline
     */
    private function appendRecetasTimeline(array &$timeline, Paciente $paciente, ?Authenticatable $user): void
    {
        if ($user === null || ! Schema::hasTable('recetas') || ! $user->can('recetas.view')) {
            return;
        }

        $tenant = app(TenantManager::class)->current()?->tenant;
        if (! TenantModuleAccess::isEnabled($tenant, 'recetas')) {
            return;
        }

        $recetas = Receta::query()
            ->where('paciente_id', $paciente->id)
            ->with([
                'lineas' => fn ($q) => $q->orderBy('orden'),
                'veterinario:id,name',
            ])
            ->orderByDesc('emitida_at')
            ->limit(200)
            ->get();

        foreach ($recetas as $r) {
            $nombres = $r->lineas
                ->pluck('nombre_medicamento')
                ->map(fn ($n) => trim((string) $n))
                ->filter()
                ->values();
            $titulo = $nombres->isNotEmpty()
                ? Str::limit($nombres->implode(', '), 140)
                : 'Receta';

            $timeline[] = [
                'kind' => 'receta',
                'id' => $r->id,
                'ocurrido_at' => $r->emitida_at->toIso8601String(),
                'titulo' => $titulo,
                'estado' => $r->estado,
                'veterinario' => $r->veterinario?->name,
                'consulta_id' => $r->consulta_id,
                'pdf_url' => route('clinica.recetas.pdf', $r),
                'puede_editar' => $user->can('recetas.update'),
                'lineas' => $r->lineas->map(fn (RecetaLinea $ln): array => [
                    'id' => $ln->id,
                    'nombre_medicamento' => $ln->nombre_medicamento,
                    'posologia' => $ln->posologia,
                    'duracion_dias' => $ln->duracion_dias,
                    'instrucciones' => $ln->instrucciones,
                ])->all(),
                'observaciones' => $this->timelineTextPreview($r->observaciones, 600),
                'examenes_complementarios' => $this->timelineTextPreview($r->examenes_complementarios, 400),
            ];
        }
    }

    private function recetaHistorialUrl(Authenticatable $user, Receta $r, string $tz): string
    {
        $at = $r->emitida_at->copy()->timezone($tz);
        $params = [
            'receta_desde' => $at->copy()->startOfMonth()->toDateString(),
            'receta_hasta' => $at->copy()->endOfMonth()->toDateString(),
        ];
        if ($user->can('recetas.update')) {
            $params['editar_receta'] = $r->id;
        }

        return route('clinica.recetas.index', $params);
    }

    /**
     * @param  Collection<int, PedidoLaboratorio>  $pedidos
     * @return list<array{
     *     id: string,
     *     estado: string,
     *     lineas_count: int,
     *     url: string,
     *     lineas: list<array{
     *         id: string,
     *         nombre_examen: string,
     *         resultado: string|null,
     *         resultado_at: string|null,
     *         resultado_archivo_url: string|null,
     *         resultado_archivo_original_name: string|null,
     *         archivo_kind: 'pdf'|'image'|'other'
     *     }>
     * }>
     */
    private function assertOrigenDelPaciente(Paciente $paciente, string $kind, string $id): void
    {
        $query = match ($kind) {
            'desparasitacion' => Desparasitacion::query(),
            'antipulga' => Antipulga::query(),
            'control' => ControlClinico::query(),
            'defuncion' => Defuncion::query(),
            'triaje' => Triaje::query(),
            'cita' => Cita::query(),
            'aplicacion' => VacunaAplicada::query(),
            'cirugia' => Cirugia::query(),
            'internamiento' => Internamiento::query(),
            'grooming' => GroomingTurno::query(),
            'hotel' => HotelEstancia::query(),
            'laboratorio' => PedidoLaboratorio::query(),
            default => abort(422),
        };

        abort_unless(
            $query->where('paciente_id', $paciente->id)->whereKey($id)->exists(),
            422,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $timeline
     */
    private function pegarArchivosEnFicha(array &$timeline, Paciente $paciente, string $tz): void
    {
        if (! Schema::hasColumn('pedidos_laboratorio', 'origen_id')) {
            return;
        }

        $pedidos = PedidoLaboratorio::query()
            ->where('paciente_id', $paciente->id)
            ->whereNotNull('origen_id')
            ->with(['lineas' => fn ($q) => $q->orderBy('orden')])
            ->get();

        $mapa = [];
        foreach ($pedidos as $pedido) {
            $key = $pedido->origen_kind.':'.$pedido->origen_id;
            foreach ($pedido->lineas as $linea) {
                if ($linea->resultado_archivo_url === null) {
                    continue;
                }

                $mapa[$key][] = [
                    'id' => $linea->id,
                    'nombre_examen' => $linea->nombre_examen,
                    'resultado' => $linea->resultado !== null && trim((string) $linea->resultado) !== ''
                        ? trim((string) $linea->resultado)
                        : null,
                    'resultado_at' => $linea->resultado_at?->timezone($tz)->toDateString(),
                    'resultado_archivo_url' => $linea->resultado_archivo_url,
                    'resultado_archivo_original_name' => $linea->resultado_archivo_original_name,
                    'archivo_kind' => $this->resultadoArchivoKind(
                        $linea->resultado_archivo_original_name,
                        $linea->resultado_archivo_path,
                    ),
                ];
            }
        }

        foreach ($timeline as &$row) {
            $key = ($row['kind'] ?? '').':'.($row['id'] ?? '');
            if (isset($mapa[$key])) {
                $row['archivos'] = $mapa[$key];
            }
        }
        unset($row);
    }

    private function timelineLaboratorioVinculo(?Authenticatable $user, $pedidos, string $tz): array
    {
        if ($user === null || ! $user->can('laboratorio.view')) {
            return [];
        }

        $out = [];
        foreach ($pedidos as $p) {
            $lineas = [];
            foreach ($p->lineas ?? [] as $linea) {
                $lineas[] = [
                    'id' => $linea->id,
                    'nombre_examen' => $linea->nombre_examen,
                    'resultado' => $linea->resultado !== null && trim((string) $linea->resultado) !== ''
                        ? trim((string) $linea->resultado)
                        : null,
                    'resultado_at' => $linea->resultado_at?->timezone($tz)->toDateString(),
                    'resultado_archivo_url' => $linea->resultado_archivo_url,
                    'resultado_archivo_original_name' => $linea->resultado_archivo_original_name,
                    'archivo_kind' => $this->resultadoArchivoKind(
                        $linea->resultado_archivo_original_name,
                        $linea->resultado_archivo_path,
                    ),
                ];
            }

            $out[] = [
                'id' => $p->id,
                'estado' => $p->estado,
                'lineas_count' => (int) ($p->lineas_count ?? count($lineas)),
                'url' => $this->pedidoLaboratorioHistorialUrl($user, $p, $tz),
                'lineas' => $lineas,
            ];
        }

        return $out;
    }

    /**
     * @return 'pdf'|'image'|'other'
     */
    private function resultadoArchivoKind(?string $originalName, ?string $path): string
    {
        $candidate = strtolower((string) ($originalName ?: $path ?: ''));
        $ext = pathinfo($candidate, PATHINFO_EXTENSION);

        if ($ext === 'pdf') {
            return 'pdf';
        }

        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
            return 'image';
        }

        return 'other';
    }

    private function pedidoLaboratorioHistorialUrl(Authenticatable $user, PedidoLaboratorio $p, string $tz): string
    {
        $at = $p->solicitado_at->copy()->timezone($tz);
        $params = [
            'pedido_desde' => $at->copy()->startOfMonth()->toDateString(),
            'pedido_hasta' => $at->copy()->endOfMonth()->toDateString(),
        ];
        if ($user->can('laboratorio.update')) {
            $params['editar_pedido_laboratorio'] = $p->id;
        }

        return route('clinica.laboratorio.index', $params);
    }

    /**
     * @param  Collection<int, Cirugia>  $cirugias
     * @return list<array{id: string, estado: string, titulo: string, url: string}>
     */
    private function timelineCirugiasVinculo(?Authenticatable $user, $cirugias, string $tz): array
    {
        if ($user === null || ! $user->can('cirugias.view')) {
            return [];
        }

        $out = [];
        foreach ($cirugias as $c) {
            $out[] = [
                'id' => $c->id,
                'estado' => $c->estado,
                'titulo' => Str::limit(trim((string) $c->nombre_procedimiento), 160) ?: '—',
                'url' => $this->cirugiaHistorialUrl($user, $c, $tz),
            ];
        }

        return $out;
    }

    private function cirugiaHistorialUrl(Authenticatable $user, Cirugia $c, string $tz): string
    {
        $at = $c->programada_at->copy()->timezone($tz);
        $params = [
            'programada_desde' => $at->copy()->startOfMonth()->toDateString(),
            'programada_hasta' => $at->copy()->endOfMonth()->toDateString(),
        ];
        if ($user->can('cirugias.update')) {
            $params['editar_cirugia'] = $c->id;
        }

        return route('clinica.cirugias.index', $params);
    }

    /**
     * @param  Collection<int, Internamiento>  $internamientos
     * @return list<array{id: string, estado: string, titulo: string, url: string}>
     */
    private function timelineInternamientosVinculo(?Authenticatable $user, $internamientos, string $tz): array
    {
        if ($user === null || ! $user->can('hospitalizacion.view')) {
            return [];
        }

        $out = [];
        foreach ($internamientos as $i) {
            $out[] = [
                'id' => $i->id,
                'estado' => $i->estado,
                'titulo' => Str::limit(trim((string) $i->motivo_ingreso), 160) ?: '—',
                'url' => $this->internamientoHistorialUrl($user, $i, $tz),
            ];
        }

        return $out;
    }

    private function internamientoHistorialUrl(Authenticatable $user, Internamiento $i, string $tz): string
    {
        $at = $i->ingreso_at->copy()->timezone($tz);
        $params = [
            'ingreso_desde' => $at->copy()->startOfMonth()->toDateString(),
            'ingreso_hasta' => $at->copy()->endOfMonth()->toDateString(),
        ];

        return route('clinica.hospitalizacion.show', $i);
    }

    /**
     * @param  Builder<Paciente>  $query
     * @return array{0: ?string, 1: ?string}
     */
    private function applyEspecieRazaFilters(Builder $query, Request $request): array
    {
        $especie = mb_substr(trim((string) $request->string('especie', '')), 0, 80);
        $raza = mb_substr(trim((string) $request->string('raza', '')), 0, 80);

        if ($especie !== '') {
            $query->whereRaw('LOWER(BTRIM(pacientes.especie)) = LOWER(?)', [$especie]);
        }

        if ($raza !== '') {
            $query->whereRaw('LOWER(BTRIM(pacientes.raza)) = LOWER(?)', [$raza]);
        }

        return [
            $especie !== '' ? $especie : null,
            $raza !== '' ? $raza : null,
        ];
    }

    /**
     * @return array{
     *     fecha_inicio: ?string,
     *     fecha_fin: ?string,
     *     estado: string,
     *     indicaciones: ?string,
     *     lineas: list<array<string, mixed>>,
     *     seguimientos: list<array<string, mixed>>
     * }|null
     */
    private function timelinePlanPayload(Consulta $c, string $tz): ?array
    {
        if (! $c->relationLoaded('planTratamiento') || $c->planTratamiento === null) {
            return null;
        }

        $plan = $c->planTratamiento;
        $lineas = $plan->relationLoaded('lineas') ? $plan->lineas : collect();
        $seguimientos = $plan->relationLoaded('seguimientos') ? $plan->seguimientos : collect();

        return [
            'fecha_inicio' => $plan->fecha_inicio?->format('d/m/Y'),
            'fecha_fin' => $plan->fecha_fin?->format('d/m/Y'),
            'estado' => (string) $plan->estado,
            'indicaciones' => $this->timelineTextPreview($plan->indicaciones, 800),
            'lineas' => $lineas
                ->map(function ($ln): array {
                    $medicamento = trim((string) ($ln->medicamento ?? ''));
                    $cantidad = $ln->cantidad !== null ? trim((string) $ln->cantidad) : '';

                    return [
                        'id' => (string) $ln->id,
                        'medicamento' => $medicamento,
                        'dosis' => $this->timelineTextPreview($ln->dosis ?? null, 80),
                        'unidad' => $this->timelineTextPreview($ln->unidad ?? null, 40),
                        'via' => $this->timelineTextPreview($ln->via ?? null, 40),
                        'frecuencia' => $this->timelineTextPreview($ln->frecuencia ?? null, 80),
                        'cantidad' => $cantidad !== '' ? $cantidad : null,
                        'notas' => $this->timelineTextPreview($ln->notas ?? null, 300),
                    ];
                })
                ->filter(fn (array $ln): bool => $ln['medicamento'] !== '')
                ->values()
                ->all(),
            'seguimientos' => $seguimientos
                ->map(function ($seg) use ($tz): array {
                    return [
                        'id' => (string) $seg->id,
                        'registrado_at' => $seg->registrado_at?->timezone($tz)->format('d/m/Y H:i'),
                        'nota' => trim((string) $seg->nota),
                        'autor' => trim((string) ($seg->creadoPor?->name ?? '')) ?: null,
                    ];
                })
                ->filter(fn (array $seg): bool => $seg['nota'] !== '')
                ->values()
                ->all(),
        ];
    }

    private function timelineTextPreview(?string $value, int $max): ?string
    {
        $t = trim((string) ($value ?? ''));
        if ($t === '') {
            return null;
        }

        return Str::limit($t, $max);
    }
}
