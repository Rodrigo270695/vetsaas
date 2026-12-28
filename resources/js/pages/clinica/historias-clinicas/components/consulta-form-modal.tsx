import { router, useForm } from '@inertiajs/react';
import { AlertTriangle, FileImage, FileText, Loader2, Plus, Trash2 } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { PacienteCombobox } from '@/components/clinica/paciente-combobox';
import { FormField, FormModal, FormSection } from '@/components/forms';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import type { ComboboxOption } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { enqueueIfOffline } from '@/lib/offline/enqueue-if-offline';
import { useOfflineSync } from '@/hooks/use-offline-sync';
import clinica from '@/routes/clinica';
import type { ConsultaHistoriaRow, PacienteHistoriaOpcion } from '../types';
import {
    ConsultaDictationBar,
    type ConsultaDictationFields,
} from './consulta-dictation-bar';
import { ConsultaEstadoBadge } from './consulta-estado-badge';
import { ConsultaHistorialFloatingPanel } from './consulta-historial-floating-panel';

export type CatalogoOpcion = { id: string; nombre: string };

export type ConsultaFormModalProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    consulta: ConsultaHistoriaRow | null;
    pacientesOpciones: readonly PacienteHistoriaOpcion[];
    serviciosClinicosOpciones?: readonly CatalogoOpcion[];
    farmacosOpciones?: readonly CatalogoOpcion[];
    medicoTratanteDefault?: string;
    pacienteIdPrefillNueva?: string | null;
    motivoPrefillNueva?: string | null;
    citaIdPrefillNueva?: string | null;
    puedeCerrarConsulta?: boolean;
};

type ExamenRow = {
    key: string;
    servicio_clinico_id: string;
    nombre: string;
};

type TerapiaRow = {
    key: string;
    farmaco_id: string;
    farmaco_nombre: string;
    dosis_volumen: string;
};

const RESULTADOS_MAX = 12;
const RESULTADO_MAX_BYTES = 12 * 1024 * 1024;
const RESULTADO_EXT = /\.(pdf|jpe?g|png|webp|gif)$/i;
const RESULTADO_MIME = new Set([
    'application/pdf',
    'image/jpeg',
    'image/png',
    'image/webp',
    'image/gif',
]);

function resultadoPermitido(file: File): boolean {
    if (file.type !== '' && RESULTADO_MIME.has(file.type)) {
        return true;
    }

    return RESULTADO_EXT.test(file.name);
}

type FormData = {
    paciente_id: string;
    cita_id: string;
    atendido_at: string;
    motivo: string;
    anotaciones: string;
    subjetivo: string;
    objetivo: string;
    analisis: string;
    plan: string;
    medico_tratante: string;
    peso_kg: string;
    temperatura_c: string;
    fc_lpm: string;
    fr_rpm: string;
    examenes: ExamenRow[];
    terapia_lineas: TerapiaRow[];
    resultados: File[];
    resultados_quitar: string[];
};

const controlClass = 'h-10 w-full min-w-0';
const FARMACOS_STORE = '/clinica/historias-clinicas/farmacos';
const SERVICIOS_STORE = '/clinica/historias-clinicas/servicios-clinicos-rapido';

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function crearCatalogo(url: string, nombre: string): Promise<CatalogoOpcion | null> {
    const res = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
        credentials: 'same-origin',
        body: JSON.stringify({ nombre }),
    });

    if (!res.ok) {
        return null;
    }

    const body = (await res.json()) as { id?: string; nombre?: string };

    if (!body.id || !body.nombre) {
        return null;
    }

    return { id: body.id, nombre: body.nombre };
}

function labelPaciente(o: PacienteHistoriaOpcion): string {
    const p = o.propietario;
    if (!p) {
        return o.nombre;
    }
    const titular =
        p.razon_social?.trim() ||
        [p.nombres, p.apellidos].filter(Boolean).join(' ').trim();
    return titular ? `${o.nombre} (${titular})` : o.nombre;
}

function toDatetimeLocalValue(iso: string): string {
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) {
        return '';
    }
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function defaultAtendidoLocal(): string {
    return toDatetimeLocalValue(new Date().toISOString());
}

function newKey(): string {
    return `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

const emptyForm: FormData = {
    paciente_id: '',
    cita_id: '',
    atendido_at: '',
    motivo: '',
    anotaciones: '',
    subjetivo: '',
    objetivo: '',
    analisis: '',
    plan: '',
    medico_tratante: '',
    peso_kg: '',
    temperatura_c: '',
    fc_lpm: '',
    fr_rpm: '',
    examenes: [],
    terapia_lineas: [],
    resultados: [],
    resultados_quitar: [],
};

function autosaveFingerprint(raw: FormData): string {
    return JSON.stringify({
        paciente_id: raw.paciente_id,
        cita_id: raw.cita_id,
        atendido_at: raw.atendido_at,
        motivo: raw.motivo.trim(),
        anotaciones: raw.anotaciones.trim(),
        subjetivo: raw.subjetivo.trim(),
        objetivo: raw.objetivo.trim(),
        analisis: raw.analisis.trim(),
        medico_tratante: raw.medico_tratante.trim(),
        peso_kg: raw.peso_kg.trim(),
        temperatura_c: raw.temperatura_c.trim(),
        fc_lpm: raw.fc_lpm.trim(),
        fr_rpm: raw.fr_rpm.trim(),
        examenes: raw.examenes
            .filter((e) => e.nombre.trim() !== '')
            .map((e) => [e.servicio_clinico_id, e.nombre.trim()]),
        terapia_lineas: raw.terapia_lineas
            .filter((l) => l.farmaco_nombre.trim() !== '')
            .map((l) => [l.farmaco_id, l.farmaco_nombre.trim(), l.dosis_volumen.trim()]),
    });
}

function vitalesListos(raw: FormData): boolean {
    const temp = raw.temperatura_c.trim();
    if (temp !== '') {
        const n = Number.parseFloat(temp);
        if (Number.isNaN(n) || n < 30 || n > 45) {
            return false;
        }
    }
    const fc = raw.fc_lpm.trim();
    if (fc !== '') {
        const n = Number.parseInt(fc, 10);
        if (Number.isNaN(n) || n < 20 || n > 400) {
            return false;
        }
    }
    const fr = raw.fr_rpm.trim();
    if (fr !== '') {
        const n = Number.parseInt(fr, 10);
        if (Number.isNaN(n) || n < 5 || n > 120) {
            return false;
        }
    }
    const peso = raw.peso_kg.trim();
    if (peso !== '' && Number.isNaN(Number.parseFloat(peso))) {
        return false;
    }

    return true;
}

function numOrNull(s: string): number | null {
    const t = s.trim();
    if (t === '') {
        return null;
    }
    const n = Number.parseInt(t, 10);
    return Number.isNaN(n) ? null : n;
}

export function ConsultaFormModal({
    open,
    onOpenChange,
    consulta,
    pacientesOpciones,
    serviciosClinicosOpciones = [],
    farmacosOpciones = [],
    medicoTratanteDefault = '',
    pacienteIdPrefillNueva = null,
    motivoPrefillNueva = null,
    citaIdPrefillNueva = null,
    puedeCerrarConsulta = false,
}: ConsultaFormModalProps) {
    const { t } = useTranslation(['historias-clinicas', 'common', 'offline']);
    const { refreshPending } = useOfflineSync();
    const isEdit = consulta !== null;
    const isCerrada = Boolean(consulta?.cerrada_at);
    const prefillIdRef = useRef<string | null>(null);

    const { data, setData, post, put, processing, errors, reset, clearErrors, transform, setDefaults } =
        useForm<FormData>(emptyForm);

    const [servicios, setServicios] = useState<CatalogoOpcion[]>([...serviciosClinicosOpciones]);
    const [farmacos, setFarmacos] = useState<CatalogoOpcion[]>([...farmacosOpciones]);
    const [ownerTouched, setOwnerTouched] = useState(false);
    const [cierreProcessing, setCierreProcessing] = useState(false);
    const [hcPanelOpen, setHcPanelOpen] = useState(false);
    const [resultadoAviso, setResultadoAviso] = useState('');
    const [autosave, setAutosave] = useState<'idle' | 'saving' | 'saved' | 'error'>('idle');
    const autosaveReady = useRef(false);
    const autosaveBaseline = useRef('');
    const autosaveTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const createdIdRef = useRef<string | null>(null);
    const autosaveInFlight = useRef(false);
    const persistAutosaveRef = useRef<(raw: FormData, fingerprint: string) => void>(() => {});
    const resultadosInputRef = useRef<HTMLInputElement>(null);
    const isEditRef = useRef(isEdit);
    isEditRef.current = isEdit;

    useEffect(() => {
        setServicios([...serviciosClinicosOpciones]);
    }, [serviciosClinicosOpciones]);

    useEffect(() => {
        setFarmacos([...farmacosOpciones]);
    }, [farmacosOpciones]);

    useEffect(() => {
        transform((raw) => {
            const next: Record<string, unknown> = {
                atendido_at: raw.atendido_at,
                motivo: raw.motivo.trim() === '' ? null : raw.motivo.trim(),
                anotaciones: raw.anotaciones.trim() === '' ? null : raw.anotaciones.trim(),
                subjetivo: raw.subjetivo.trim() === '' ? null : raw.subjetivo.trim(),
                objetivo: raw.objetivo.trim() === '' ? null : raw.objetivo.trim(),
                analisis: raw.analisis.trim() === '' ? null : raw.analisis.trim(),
                plan: null,
                medico_tratante:
                    raw.medico_tratante.trim() === '' ? null : raw.medico_tratante.trim(),
                examenes: raw.examenes
                    .filter((e) => e.nombre.trim() !== '')
                    .map((e) => ({
                        servicio_clinico_id: e.servicio_clinico_id || null,
                        nombre: e.nombre.trim(),
                    })),
                terapia_lineas: raw.terapia_lineas
                    .filter((l) => l.farmaco_nombre.trim() !== '')
                    .map((l) => ({
                        farmaco_id: l.farmaco_id || null,
                        farmaco_nombre: l.farmaco_nombre.trim(),
                        dosis_volumen:
                            l.dosis_volumen.trim() === '' ? null : l.dosis_volumen.trim(),
                    })),
                resultados: raw.resultados,
                resultados_quitar: raw.resultados_quitar,
            };
            const peso = raw.peso_kg.trim();
            next.peso_kg = peso === '' ? null : Number.parseFloat(peso);
            const temp = raw.temperatura_c.trim();
            next.temperatura_c = temp === '' ? null : Number.parseFloat(temp);
            next.fc_lpm = numOrNull(raw.fc_lpm);
            next.fr_rpm = numOrNull(raw.fr_rpm);
            if (!isEditRef.current && raw.paciente_id) {
                next.paciente_id = raw.paciente_id;
            }
            if (!isEditRef.current && raw.cita_id) {
                next.cita_id = raw.cita_id;
            }

            return next;
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    useEffect(() => {
        if (!open) {
            return;
        }
        if (consulta) {
            setData({
                paciente_id: consulta.historia_clinica.paciente?.id ?? '',
                cita_id: '',
                atendido_at: toDatetimeLocalValue(consulta.atendido_at),
                motivo: consulta.motivo ?? '',
                anotaciones: consulta.anotaciones ?? '',
                subjetivo: consulta.subjetivo ?? '',
                objetivo: consulta.objetivo ?? '',
                analisis: consulta.analisis ?? '',
                plan: '',
                medico_tratante:
                    consulta.medico_tratante?.trim() ||
                    consulta.veterinario?.name ||
                    medicoTratanteDefault ||
                    '',
                peso_kg:
                    consulta.peso_kg != null && consulta.peso_kg !== ''
                        ? String(consulta.peso_kg)
                        : '',
                temperatura_c:
                    consulta.temperatura_c != null && consulta.temperatura_c !== ''
                        ? String(consulta.temperatura_c)
                        : '',
                fc_lpm: consulta.fc_lpm != null ? String(consulta.fc_lpm) : '',
                fr_rpm: consulta.fr_rpm != null ? String(consulta.fr_rpm) : '',
                examenes: (consulta.examenes ?? []).map((e) => ({
                    key: e.id,
                    servicio_clinico_id: e.servicio_clinico_id ?? '',
                    nombre: e.nombre,
                })),
                terapia_lineas: (consulta.terapia_lineas ?? []).map((l) => ({
                    key: l.id,
                    farmaco_id: l.farmaco_id ?? '',
                    farmaco_nombre: l.farmaco_nombre,
                    dosis_volumen: l.dosis_volumen ?? '',
                })),
                resultados: [],
                resultados_quitar: [],
            });
        } else {
            const pre = pacienteIdPrefillNueva ?? '';
            const initial: FormData = {
                ...emptyForm,
                paciente_id: pre,
                cita_id: citaIdPrefillNueva?.trim() ? citaIdPrefillNueva.trim() : '',
                motivo: motivoPrefillNueva?.trim() ? motivoPrefillNueva.trim() : '',
                medico_tratante: medicoTratanteDefault,
                atendido_at: defaultAtendidoLocal(),
            };
            setData(initial);
            createdIdRef.current = null;
            autosaveBaseline.current = autosaveFingerprint(initial);
            if (pre && prefillIdRef.current !== pre) {
                prefillIdRef.current = pre;
            }
        }
        setDefaults();
        setOwnerTouched(false);
        setResultadoAviso('');
        setAutosave('idle');
        autosaveReady.current = false;
        if (consulta) {
            createdIdRef.current = null;
        }
        if (consulta) {
            autosaveBaseline.current = autosaveFingerprint({
            paciente_id: consulta.historia_clinica.paciente?.id ?? '',
            cita_id: '',
            atendido_at: toDatetimeLocalValue(consulta.atendido_at),
            motivo: consulta.motivo ?? '',
            anotaciones: consulta.anotaciones ?? '',
            subjetivo: consulta.subjetivo ?? '',
            objetivo: consulta.objetivo ?? '',
            analisis: consulta.analisis ?? '',
            plan: '',
            medico_tratante:
                consulta.medico_tratante?.trim() ||
                consulta.veterinario?.name ||
                medicoTratanteDefault ||
                '',
            peso_kg:
                consulta.peso_kg != null && consulta.peso_kg !== ''
                    ? String(consulta.peso_kg)
                    : '',
            temperatura_c:
                consulta.temperatura_c != null && consulta.temperatura_c !== ''
                    ? String(consulta.temperatura_c)
                    : '',
            fc_lpm: consulta.fc_lpm != null ? String(consulta.fc_lpm) : '',
            fr_rpm: consulta.fr_rpm != null ? String(consulta.fr_rpm) : '',
            examenes: (consulta.examenes ?? []).map((e) => ({
                key: e.id,
                servicio_clinico_id: e.servicio_clinico_id ?? '',
                nombre: e.nombre,
            })),
            terapia_lineas: (consulta.terapia_lineas ?? []).map((l) => ({
                key: l.id,
                farmaco_id: l.farmaco_id ?? '',
                farmaco_nombre: l.farmaco_nombre,
                dosis_volumen: l.dosis_volumen ?? '',
            })),
            resultados: [],
            resultados_quitar: [],
        });
        }
        clearErrors();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, consulta?.id, pacienteIdPrefillNueva, motivoPrefillNueva, citaIdPrefillNueva, medicoTratanteDefault]);

    const servicioOptions = useMemo<readonly ComboboxOption[]>(
        () => servicios.map((s) => ({ value: s.id, label: s.nombre })),
        [servicios],
    );

    const farmacoOptions = useMemo<readonly ComboboxOption[]>(
        () => farmacos.map((f) => ({ value: f.id, label: f.nombre })),
        [farmacos],
    );

    const canSubmit =
        !isCerrada &&
        data.atendido_at.trim().length > 0 &&
        !processing &&
        (isEdit || data.paciente_id.length > 0);

    useEffect(() => {
        if (!open || isCerrada) {
            return;
        }
        if (!autosaveReady.current) {
            if (
                autosaveBaseline.current !== '' &&
                autosaveFingerprint(data) === autosaveBaseline.current
            ) {
                autosaveReady.current = true;
            }
            return;
        }
        if (data.atendido_at.trim() === '' || !vitalesListos(data)) {
            return;
        }
        if (data.resultados.length > 0 || data.resultados_quitar.length > 0) {
            return;
        }
        const consultaId = consulta?.id ?? createdIdRef.current;
        if (!consultaId && data.paciente_id.trim() === '') {
            return;
        }

        const fingerprint = autosaveFingerprint(data);
        if (fingerprint === autosaveBaseline.current) {
            return;
        }

        if (autosaveTimer.current) {
            clearTimeout(autosaveTimer.current);
        }

        autosaveTimer.current = setTimeout(() => {
            persistAutosaveRef.current(data, fingerprint);
        }, 1200);

        return () => {
            if (autosaveTimer.current) {
                clearTimeout(autosaveTimer.current);
            }
        };
    }, [open, isCerrada, consulta, data]);

    const buildCreatePayload = (raw: FormData): Record<string, unknown> => {
        const next: Record<string, unknown> = {
            atendido_at: raw.atendido_at,
            motivo: raw.motivo.trim() === '' ? null : raw.motivo.trim(),
            anotaciones: raw.anotaciones.trim() === '' ? null : raw.anotaciones.trim(),
            subjetivo: raw.subjetivo.trim() === '' ? null : raw.subjetivo.trim(),
            objetivo: raw.objetivo.trim() === '' ? null : raw.objetivo.trim(),
            analisis: raw.analisis.trim() === '' ? null : raw.analisis.trim(),
            plan: null,
            medico_tratante:
                raw.medico_tratante.trim() === '' ? null : raw.medico_tratante.trim(),
            examenes: raw.examenes
                .filter((e) => e.nombre.trim() !== '')
                .map((e) => ({
                    servicio_clinico_id: e.servicio_clinico_id || null,
                    nombre: e.nombre.trim(),
                })),
            terapia_lineas: raw.terapia_lineas
                .filter((l) => l.farmaco_nombre.trim() !== '')
                .map((l) => ({
                    farmaco_id: l.farmaco_id || null,
                    farmaco_nombre: l.farmaco_nombre.trim(),
                    dosis_volumen:
                        l.dosis_volumen.trim() === '' ? null : l.dosis_volumen.trim(),
                })),
        };
        const peso = raw.peso_kg.trim();
        next.peso_kg = peso === '' ? null : Number.parseFloat(peso);
        const temp = raw.temperatura_c.trim();
        next.temperatura_c = temp === '' ? null : Number.parseFloat(temp);
        next.fc_lpm = numOrNull(raw.fc_lpm);
        next.fr_rpm = numOrNull(raw.fr_rpm);
        if (raw.paciente_id) {
            next.paciente_id = raw.paciente_id;
        }
        if (raw.cita_id) {
            next.cita_id = raw.cita_id;
        }

        return next;
    };

    const dataRef = useRef(data);
    dataRef.current = data;
    const openRef = useRef(open);
    openRef.current = open;

    persistAutosaveRef.current = (raw, fingerprint) => {
        if (autosaveInFlight.current || !openRef.current || isCerrada) {
            return;
        }
        if (raw.atendido_at.trim() === '' || !vitalesListos(raw)) {
            return;
        }
        if (raw.resultados.length > 0 || raw.resultados_quitar.length > 0) {
            return;
        }
        if (fingerprint === autosaveBaseline.current) {
            return;
        }

        const consultaId = consulta?.id ?? createdIdRef.current;
        if (!consultaId && raw.paciente_id.trim() === '') {
            return;
        }

        const payload = buildCreatePayload(raw);
        autosaveInFlight.current = true;
        setAutosave('saving');

        const finish = (ok: boolean) => {
            autosaveInFlight.current = false;
            if (!ok) {
                if (openRef.current) {
                    setAutosave('error');
                }
                return;
            }

            autosaveBaseline.current = fingerprint;
            if (openRef.current) {
                setAutosave('saved');
            }

            const latest = dataRef.current;
            const latestFp = autosaveFingerprint(latest);
            if (
                openRef.current &&
                latestFp !== autosaveBaseline.current &&
                latest.resultados.length === 0 &&
                latest.resultados_quitar.length === 0
            ) {
                persistAutosaveRef.current(latest, latestFp);
            }
        };

        if (consultaId) {
            delete payload.paciente_id;
            delete payload.cita_id;
            payload.resultados_quitar = [];
            router.put(clinica.historiasClinicas.consultas.update.url(consultaId), payload, {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => finish(true),
                onError: () => finish(false),
            });

            return;
        }

        payload.autosave = true;
        router.post(clinica.historiasClinicas.consultas.store.url(), payload, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const flash = page.props.flash as { consulta_id?: string | null } | null;
                if (typeof flash?.consulta_id !== 'string' || flash.consulta_id === '') {
                    finish(false);
                    return;
                }
                createdIdRef.current = flash.consulta_id;
                finish(true);
            },
            onError: () => finish(false),
        });
    };

    const flushAutosave = () => {
        if (isCerrada || !autosaveReady.current) {
            return;
        }
        const raw = dataRef.current;
        if (autosaveTimer.current) {
            clearTimeout(autosaveTimer.current);
            autosaveTimer.current = null;
        }
        persistAutosaveRef.current(raw, autosaveFingerprint(raw));
    };

    const closeModal = (next: boolean) => {
        if (!next) {
            flushAutosave();
        }
        onOpenChange(next);
    };

    const onSubmit = (e: FormEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (isCerrada) {
            return;
        }
        const onSuccess = () => {
            reset();
            clearErrors();
            closeModal(false);
        };

        const conArchivos = data.resultados.length > 0;
        const submitOptions = {
            preserveScroll: true,
            forceFormData: conArchivos,
            onSuccess,
        };

        if (autosaveTimer.current) {
            clearTimeout(autosaveTimer.current);
            autosaveTimer.current = null;
        }
        autosaveBaseline.current = autosaveFingerprint(data);

        const existingId = consulta?.id ?? createdIdRef.current;
        if (existingId) {
            put(clinica.historiasClinicas.consultas.update.url(existingId), submitOptions);

            return;
        }

        void (async () => {
            if (conArchivos) {
                post(clinica.historiasClinicas.consultas.store.url(), submitOptions);

                return;
            }

            const queued = await enqueueIfOffline(
                'clinica.consulta.create',
                buildCreatePayload(data),
                {
                    refreshPending,
                    onSuccess,
                    title: t('offline:consulta.queued_title'),
                    description: t('offline:consulta.queued_body'),
                },
            );

            if (queued) {
                return;
            }

            post(clinica.historiasClinicas.consultas.store.url(), submitOptions);
        })();
    };

    const pacienteNombreEdit =
        consulta && consulta.historia_clinica.paciente
            ? labelPaciente({
                  id: consulta.historia_clinica.paciente.id,
                  nombre: consulta.historia_clinica.paciente.nombre,
                  propietario: consulta.historia_clinica.paciente.propietario ?? {
                      id: '',
                      nombres: '',
                      apellidos: null,
                      razon_social: null,
                  },
              })
            : '';

    const selectedPacienteId = isEdit
        ? (consulta?.historia_clinica.paciente?.id ?? null)
        : data.paciente_id || null;

    const selectedPacienteNombre = useMemo(() => {
        if (!selectedPacienteId) {
            return null;
        }
        if (isEdit) {
            return pacienteNombreEdit || null;
        }
        const opt = pacientesOpciones.find((o) => o.id === selectedPacienteId);

        return opt ? labelPaciente(opt) : null;
    }, [isEdit, pacienteNombreEdit, pacientesOpciones, selectedPacienteId]);

    useEffect(() => {
        if (!open || !selectedPacienteId) {
            setHcPanelOpen(false);
        }
    }, [open, selectedPacienteId]);

    const fieldDisabled = isCerrada || processing;

    const applyDictationFields = (fields: ConsultaDictationFields) => {
        const mergeText = (current: string, incoming: string | null): string => {
            const next = (incoming ?? '').trim();
            if (next === '') {
                return current;
            }
            const cur = current.trim();
            if (cur === '') {
                return next;
            }
            return `${cur}\n${next}`;
        };

        setData((prev) => ({
            ...prev,
            // Dictado: solo anamnesis + vitales (el resto del relato va en subjetivo).
            subjetivo: mergeText(prev.subjetivo, fields.subjetivo),
            peso_kg: prev.peso_kg.trim() === '' && fields.peso_kg ? fields.peso_kg : prev.peso_kg,
            temperatura_c:
                prev.temperatura_c.trim() === '' && fields.temperatura_c
                    ? fields.temperatura_c
                    : prev.temperatura_c,
            fc_lpm: prev.fc_lpm.trim() === '' && fields.fc_lpm ? fields.fc_lpm : prev.fc_lpm,
            fr_rpm: prev.fr_rpm.trim() === '' && fields.fr_rpm ? fields.fr_rpm : prev.fr_rpm,
        }));
    };

    const createServicio = (query: string, rowKey: string) => {
        const nombre = query.trim();
        if (nombre === '') {
            return;
        }
        void crearCatalogo(SERVICIOS_STORE, nombre).then((nueva) => {
            if (!nueva) {
                return;
            }

            setServicios((current) =>
                current.some((item) => item.id === nueva.id) ? current : [...current, nueva],
            );
            setData((prev) => ({
                ...prev,
                examenes: prev.examenes.map((e) =>
                    e.key === rowKey
                        ? {
                              ...e,
                              servicio_clinico_id: nueva.id,
                              nombre: nueva.nombre,
                          }
                        : e,
                ),
            }));
        });
    };

    const createFarmaco = (query: string, rowKey: string) => {
        const nombre = query.trim();
        if (nombre === '') {
            return;
        }
        void crearCatalogo(FARMACOS_STORE, nombre).then((nueva) => {
            if (!nueva) {
                return;
            }

            setFarmacos((current) =>
                current.some((item) => item.id === nueva.id) ? current : [...current, nueva],
            );
            setData((prev) => ({
                ...prev,
                terapia_lineas: prev.terapia_lineas.map((l) =>
                    l.key === rowKey
                        ? {
                              ...l,
                              farmaco_id: nueva.id,
                              farmaco_nombre: nueva.nombre,
                          }
                        : l,
                ),
            }));
        });
    };

    const cierreBusy = cierreProcessing || processing;

    const onCerrar = () => {
        if (!consulta || !puedeCerrarConsulta) {
            return;
        }
        setCierreProcessing(true);
        router.post(
            clinica.historiasClinicas.consultas.cerrar.url({ consulta: consulta.id }),
            {},
            {
                preserveScroll: true,
                onFinish: () => setCierreProcessing(false),
                onSuccess: () => closeModal(false),
            },
        );
    };

    const onReabrir = () => {
        if (!consulta || !puedeCerrarConsulta) {
            return;
        }
        setCierreProcessing(true);
        router.post(
            clinica.historiasClinicas.consultas.reabrir.url({ consulta: consulta.id }),
            {},
            {
                preserveScroll: true,
                onFinish: () => setCierreProcessing(false),
                onSuccess: () => closeModal(false),
            },
        );
    };

    return (
        <>
        <FormModal
            open={open}
            onOpenChange={closeModal}
            title={isEdit ? t('form.title_edit') : t('form.title_create')}
            description={t('description')}
            size="lg"
            onSubmit={onSubmit}
            footer={
                <>
                    {isEdit && consulta && puedeCerrarConsulta ? (
                        isCerrada ? (
                            <Button
                                type="button"
                                variant="outline"
                                className="cursor-pointer"
                                disabled={cierreBusy}
                                onClick={onReabrir}
                            >
                                {cierreBusy && <Loader2 className="mr-2 size-4 animate-spin" aria-hidden />}
                                {t('form.reabrir')}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                className="cursor-pointer border-0 bg-amber-500 text-white hover:bg-amber-600 focus-visible:ring-amber-500/40 dark:bg-amber-600 dark:hover:bg-amber-500"
                                disabled={cierreBusy}
                                onClick={onCerrar}
                            >
                                {cierreBusy && <Loader2 className="mr-2 size-4 animate-spin" aria-hidden />}
                                {t('form.cerrar')}
                            </Button>
                        )
                    ) : null}
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => closeModal(false)}
                        disabled={processing}
                        className="cursor-pointer"
                    >
                        {t('common:actions.cancel')}
                    </Button>
                    <Button type="submit" disabled={!canSubmit || autosave === 'saving'} className="cursor-pointer gap-2">
                        {processing && <Loader2 className="size-4 animate-spin" aria-hidden />}
                        {isEdit ? t('form.submit_edit') : t('form.submit_create')}
                    </Button>
                </>
            }
        >
            <div className="flex flex-col gap-5">
                {!isCerrada ? (
                    <div className="flex items-start gap-2 rounded-md border border-amber-200/60 bg-amber-50/50 px-3 py-2 text-sm text-amber-900 dark:border-amber-800/30 dark:bg-amber-950/20 dark:text-amber-100">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                        <div className="min-w-0">
                            {isEdit ? (
                                <>
                                    <ConsultaEstadoBadge
                                        cerradaAt={null}
                                        atendidoAt={consulta?.atendido_at}
                                    />
                                    <p className="mt-1.5">{t('form.abierta_banner')}</p>
                                </>
                            ) : null}
                            <p className={isEdit ? 'mt-1 text-xs' : 'text-xs'}>
                                {autosave === 'saving'
                                    ? t('form.autosave_saving')
                                    : autosave === 'saved'
                                      ? t('form.autosave_saved')
                                      : autosave === 'error'
                                        ? t('form.autosave_error')
                                        : data.paciente_id.trim() === '' && !isEdit
                                          ? t('form.autosave_need_paciente')
                                          : t('form.autosave_hint')}
                            </p>
                        </div>
                    </div>
                ) : null}
                {isEdit && isCerrada ? (
                    <div className="flex items-center gap-2 rounded-md border border-emerald-200/60 bg-emerald-50/40 px-3 py-2 text-sm dark:border-emerald-800/30 dark:bg-emerald-950/20">
                        <ConsultaEstadoBadge cerradaAt={consulta.cerrada_at} />
                        <span className="text-muted-foreground">{t('form.cerrada_hint')}</span>
                    </div>
                ) : null}
                {!isCerrada ? (
                    <ConsultaDictationBar
                        disabled={fieldDisabled}
                        onFields={(fields) => applyDictationFields(fields)}
                    />
                ) : null}

                <FormSection
                    index={0}
                    title={t('form.section_main')}
                    columns={2}
                    className="gap-4"
                    actions={
                        selectedPacienteId ? (
                            <button
                                type="button"
                                className="cursor-pointer text-sm font-medium text-primary underline-offset-4 hover:underline"
                                onClick={() => setHcPanelOpen(true)}
                            >
                                {t('form.ver_hc')}
                            </button>
                        ) : null
                    }
                >
                    {!isEdit ? (
                        <FormField
                            id="hc-paciente"
                            label={t('form.paciente')}
                            required
                            error={errors.paciente_id}
                            className="min-w-0"
                        >
                            <PacienteCombobox
                                id="hc-paciente"
                                pacientes={pacientesOpciones}
                                value={data.paciente_id || null}
                                onChange={(v) => {
                                    setOwnerTouched(true);
                                    setData('paciente_id', v ?? '');
                                }}
                                placeholder={t('form.paciente_placeholder')}
                                searchPlaceholder={t('form.paciente_search')}
                                emptyMessage={t('form.paciente_empty')}
                                clearable={false}
                                disabled={Boolean(pacienteIdPrefillNueva) || processing}
                                className={`${controlClass} cursor-pointer`}
                                aria-invalid={ownerTouched && !data.paciente_id}
                                disabled={fieldDisabled}
                            />
                        </FormField>
                    ) : (
                        <FormField
                            id="hc-paciente-ro"
                            label={t('form.paciente')}
                            hint={t('form.paciente_locked_hint')}
                            className="min-w-0"
                        >
                            <Input
                                id="hc-paciente-ro"
                                readOnly
                                value={pacienteNombreEdit}
                                className={`${controlClass} cursor-not-allowed bg-muted/40`}
                            />
                        </FormField>
                    )}
                    <FormField
                        id="hc-atendido"
                        label={t('form.atendido_at')}
                        required
                        error={errors.atendido_at}
                        className="min-w-0"
                    >
                        <Input
                            id="hc-atendido"
                            key={isEdit ? `edit-${consulta?.id ?? ''}` : 'create'}
                            type="datetime-local"
                            value={data.atendido_at}
                            onChange={(e) => setData('atendido_at', e.target.value)}
                            className={controlClass}
                            disabled={fieldDisabled}
                        />
                    </FormField>

                    <FormField id="hc-peso" label={t('form.peso_kg')} error={errors.peso_kg} className="min-w-0">
                        <Input
                            id="hc-peso"
                            inputMode="decimal"
                            value={data.peso_kg}
                            onChange={(e) => setData('peso_kg', e.target.value)}
                            placeholder={t('form.peso_placeholder')}
                            className={controlClass}
                            disabled={fieldDisabled}
                        />
                    </FormField>
                    <FormField
                        id="hc-temp"
                        label={t('form.temperatura_c')}
                        error={errors.temperatura_c}
                        className="min-w-0"
                    >
                        <Input
                            id="hc-temp"
                            inputMode="decimal"
                            value={data.temperatura_c}
                            onChange={(e) => setData('temperatura_c', e.target.value)}
                            placeholder={t('form.vital_placeholder')}
                            className={controlClass}
                            disabled={fieldDisabled}
                        />
                    </FormField>
                    <FormField id="hc-fc" label={t('form.fc_lpm')} error={errors.fc_lpm} className="min-w-0">
                        <Input
                            id="hc-fc"
                            inputMode="numeric"
                            value={data.fc_lpm}
                            onChange={(e) => setData('fc_lpm', e.target.value)}
                            placeholder={t('form.vital_placeholder')}
                            className={controlClass}
                            disabled={fieldDisabled}
                        />
                    </FormField>
                    <FormField id="hc-fr" label={t('form.fr_rpm')} error={errors.fr_rpm} className="min-w-0">
                        <Input
                            id="hc-fr"
                            inputMode="numeric"
                            value={data.fr_rpm}
                            onChange={(e) => setData('fr_rpm', e.target.value)}
                            placeholder={t('form.vital_placeholder')}
                            className={controlClass}
                            disabled={fieldDisabled}
                        />
                    </FormField>

                    <FormField
                        id="hc-motivo"
                        label={t('form.motivo')}
                        error={errors.motivo}
                        className="min-w-0 sm:col-span-2"
                    >
                        <Textarea
                            id="hc-motivo"
                            value={data.motivo}
                            onChange={(e) => setData('motivo', e.target.value)}
                            rows={2}
                            placeholder={t('form.motivo_placeholder')}
                            className={`${controlClass} min-h-16`}
                            disabled={fieldDisabled}
                        />
                    </FormField>

                    <FormField
                        id="hc-anamnesis"
                        label={t('form.anamnesis')}
                        error={errors.subjetivo}
                        className="min-w-0 sm:col-span-2"
                    >
                        <Textarea
                            id="hc-anamnesis"
                            value={data.subjetivo}
                            onChange={(e) => setData('subjetivo', e.target.value)}
                            rows={3}
                            className={`${controlClass} min-h-22`}
                            disabled={fieldDisabled}
                        />
                    </FormField>
                    <FormField
                        id="hc-hallazgos"
                        label={t('form.hallazgos')}
                        error={errors.objetivo}
                        className="min-w-0 sm:col-span-2"
                    >
                        <Textarea
                            id="hc-hallazgos"
                            value={data.objetivo}
                            onChange={(e) => setData('objetivo', e.target.value)}
                            rows={3}
                            className={`${controlClass} min-h-22`}
                            disabled={fieldDisabled}
                        />
                    </FormField>

                    <div className="sm:col-span-2 space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-sm font-medium">{t('form.examenes')}</p>
                            <Button
                                type="button"
                                size="sm"
                                className="cursor-pointer gap-1.5"
                                disabled={fieldDisabled}
                                onClick={() =>
                                    setData('examenes', [
                                        ...data.examenes,
                                        { key: newKey(), servicio_clinico_id: '', nombre: '' },
                                    ])
                                }
                            >
                                <Plus className="size-3.5" strokeWidth={2.5} />
                                {t('form.examenes_add')}
                            </Button>
                        </div>
                        {data.examenes.length === 0 ? (
                            <p className="text-xs text-muted-foreground">{t('form.examenes_empty')}</p>
                        ) : (
                            <ul className="space-y-2">
                                {data.examenes.map((row) => (
                                    <li key={row.key} className="flex items-start gap-2">
                                        <div className="min-w-0 flex-1">
                                            <Combobox
                                                options={servicioOptions}
                                                value={row.servicio_clinico_id || null}
                                                onChange={(v) => {
                                                    const found = servicios.find((s) => s.id === v);
                                                    setData(
                                                        'examenes',
                                                        data.examenes.map((e) =>
                                                            e.key === row.key
                                                                ? {
                                                                      ...e,
                                                                      servicio_clinico_id: v ?? '',
                                                                      nombre: found?.nombre ?? e.nombre,
                                                                  }
                                                                : e,
                                                        ),
                                                    );
                                                }}
                                                placeholder={t('form.examenes_placeholder')}
                                                searchPlaceholder={t('form.examenes_search')}
                                                emptyMessage={t('form.examenes_empty_search')}
                                                clearable
                                                disabled={fieldDisabled}
                                                onCreateOption={(q) => createServicio(q, row.key)}
                                                createOptionLabel={(q) =>
                                                    t('form.examenes_create', { nombre: q })
                                                }
                                            />
                                        </div>
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="ghost"
                                            className="size-9 shrink-0 cursor-pointer"
                                            disabled={fieldDisabled}
                                            onClick={() =>
                                                setData(
                                                    'examenes',
                                                    data.examenes.filter((e) => e.key !== row.key),
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4 text-destructive" />
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    <div className="space-y-2 sm:col-span-2">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-sm font-medium">{t('form.resultados')}</p>
                            <Button
                                type="button"
                                size="sm"
                                className="cursor-pointer gap-1.5"
                                disabled={fieldDisabled}
                                onClick={() => resultadosInputRef.current?.click()}
                            >
                                <Plus className="size-3.5" strokeWidth={2.5} />
                                {t('form.resultados_add')}
                            </Button>
                            <input
                                ref={resultadosInputRef}
                                type="file"
                                className="hidden"
                                multiple
                                accept="application/pdf,image/jpeg,image/png,image/webp,image/gif,.pdf,.jpg,.jpeg,.png,.webp,.gif"
                                disabled={fieldDisabled}
                                onChange={(event) => {
                                    const list = event.target.files;
                                    const guardados = (consulta?.resultados ?? []).filter(
                                        (row) => !data.resultados_quitar.includes(row.id),
                                    );
                                    const next = [...data.resultados];
                                    let aviso = '';
                                    if (list) {
                                        for (const file of Array.from(list)) {
                                            if (guardados.length + next.length >= RESULTADOS_MAX) {
                                                aviso = t('form.resultados_max');
                                                break;
                                            }
                                            if (!resultadoPermitido(file)) {
                                                aviso = t('form.resultados_tipo');
                                                continue;
                                            }
                                            if (file.size > RESULTADO_MAX_BYTES) {
                                                aviso = t('form.resultados_tamano');
                                                continue;
                                            }
                                            next.push(file);
                                        }
                                    }
                                    setData('resultados', next);
                                    setResultadoAviso(aviso);
                                    event.target.value = '';
                                }}
                            />
                        </div>
                        <p className="text-xs text-muted-foreground">{t('form.resultados_help')}</p>
                        {(consulta?.resultados ?? []).filter((row) => !data.resultados_quitar.includes(row.id)).length === 0 &&
                        data.resultados.length === 0 ? (
                            <p className="text-xs text-muted-foreground">{t('form.resultados_empty')}</p>
                        ) : (
                            <ul className="space-y-1.5">
                                {(consulta?.resultados ?? [])
                                    .filter((row) => !data.resultados_quitar.includes(row.id))
                                    .map((row) => (
                                        <li
                                            key={row.id}
                                            className="flex items-center gap-2 rounded-lg border border-border/60 bg-muted/15 px-2 py-1.5"
                                        >
                                            {row.mime === 'application/pdf' ? (
                                                <FileText className="size-4 shrink-0 text-sky-700" />
                                            ) : (
                                                <FileImage className="size-4 shrink-0 text-sky-700" />
                                            )}
                                            {row.url ? (
                                                <a
                                                    href={row.url}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    className="min-w-0 flex-1 truncate text-sm font-medium text-sky-800 hover:underline dark:text-sky-200"
                                                >
                                                    {row.original_name}
                                                </a>
                                            ) : (
                                                <span className="min-w-0 flex-1 truncate text-sm">{row.original_name}</span>
                                            )}
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                className="size-8 shrink-0 cursor-pointer"
                                                disabled={fieldDisabled}
                                                onClick={() =>
                                                    setData('resultados_quitar', [...data.resultados_quitar, row.id])
                                                }
                                            >
                                                <Trash2 className="size-4 text-destructive" />
                                            </Button>
                                        </li>
                                    ))}
                                {data.resultados.map((file, index) => (
                                    <li
                                        key={`${file.name}-${file.size}-${index}`}
                                        className="flex items-center gap-2 rounded-lg border border-dashed border-sky-400/50 bg-sky-500/5 px-2 py-1.5"
                                    >
                                        {file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf') ? (
                                            <FileText className="size-4 shrink-0 text-sky-700" />
                                        ) : (
                                            <FileImage className="size-4 shrink-0 text-sky-700" />
                                        )}
                                        <span className="min-w-0 flex-1 truncate text-sm">{file.name}</span>
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="ghost"
                                            className="size-8 shrink-0 cursor-pointer"
                                            disabled={fieldDisabled}
                                            onClick={() =>
                                                setData(
                                                    'resultados',
                                                    data.resultados.filter((_, i) => i !== index),
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4 text-destructive" />
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        {resultadoAviso ? <p className="text-xs text-destructive">{resultadoAviso}</p> : null}
                        {(() => {
                            const serverError = Object.entries(errors).find(
                                ([key, value]) =>
                                    (key === 'resultados' || key.startsWith('resultados.')) &&
                                    typeof value === 'string' &&
                                    value !== '',
                            );

                            return serverError ? (
                                <p className="text-xs text-destructive">{serverError[1]}</p>
                            ) : null;
                        })()}
                    </div>

                    <FormField
                        id="hc-dx"
                        label={t('form.diagnostico')}
                        error={errors.analisis}
                        className="min-w-0 sm:col-span-2"
                    >
                        <Textarea
                            id="hc-dx"
                            value={data.analisis}
                            onChange={(e) => setData('analisis', e.target.value)}
                            rows={3}
                            className={`${controlClass} min-h-22`}
                            disabled={fieldDisabled}
                        />
                    </FormField>

                    <div className="sm:col-span-2 space-y-2">
                        <div className="flex items-center justify-between gap-2">
                            <p className="text-sm font-medium">{t('form.plan_terapeutico')}</p>
                            <Button
                                type="button"
                                size="sm"
                                className="cursor-pointer gap-1.5"
                                disabled={fieldDisabled}
                                onClick={() =>
                                    setData('terapia_lineas', [
                                        ...data.terapia_lineas,
                                        {
                                            key: newKey(),
                                            farmaco_id: '',
                                            farmaco_nombre: '',
                                            dosis_volumen: '',
                                        },
                                    ])
                                }
                            >
                                <Plus className="size-3.5" strokeWidth={2.5} />
                                {t('form.plan_add')}
                            </Button>
                        </div>
                        {data.terapia_lineas.length === 0 ? (
                            <p className="text-xs text-muted-foreground">{t('form.plan_empty')}</p>
                        ) : (
                            <ul className="space-y-2">
                                {data.terapia_lineas.map((row) => (
                                    <li
                                        key={row.key}
                                        className="grid gap-2 rounded-lg border border-border/60 bg-muted/15 p-2 sm:grid-cols-[1fr_1fr_auto]"
                                    >
                                        <Combobox
                                            options={farmacoOptions}
                                            value={row.farmaco_id || null}
                                            onChange={(v) => {
                                                const found = farmacos.find((f) => f.id === v);
                                                setData(
                                                    'terapia_lineas',
                                                    data.terapia_lineas.map((l) =>
                                                        l.key === row.key
                                                            ? {
                                                                  ...l,
                                                                  farmaco_id: v ?? '',
                                                                  farmaco_nombre:
                                                                      found?.nombre ?? l.farmaco_nombre,
                                                              }
                                                            : l,
                                                    ),
                                                );
                                            }}
                                            placeholder={t('form.farmaco_placeholder')}
                                            searchPlaceholder={t('form.farmaco_search')}
                                            emptyMessage={t('form.farmaco_empty')}
                                            clearable
                                            disabled={fieldDisabled}
                                            onCreateOption={(q) => createFarmaco(q, row.key)}
                                            createOptionLabel={(q) =>
                                                t('form.farmaco_create', { nombre: q })
                                            }
                                        />
                                        <Input
                                            value={row.dosis_volumen}
                                            onChange={(e) =>
                                                setData(
                                                    'terapia_lineas',
                                                    data.terapia_lineas.map((l) =>
                                                        l.key === row.key
                                                            ? { ...l, dosis_volumen: e.target.value }
                                                            : l,
                                                    ),
                                                )
                                            }
                                            placeholder={t('form.dosis_placeholder')}
                                            className={controlClass}
                                            disabled={fieldDisabled}
                                        />
                                        <Button
                                            type="button"
                                            size="icon"
                                            variant="ghost"
                                            className="size-9 cursor-pointer"
                                            disabled={fieldDisabled}
                                            onClick={() =>
                                                setData(
                                                    'terapia_lineas',
                                                    data.terapia_lineas.filter((l) => l.key !== row.key),
                                                )
                                            }
                                        >
                                            <Trash2 className="size-4 text-destructive" />
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    <FormField
                        id="hc-anotaciones"
                        label={t('form.anotaciones')}
                        error={errors.anotaciones}
                        className="min-w-0 sm:col-span-2"
                    >
                        <Textarea
                            id="hc-anotaciones"
                            value={data.anotaciones}
                            onChange={(e) => setData('anotaciones', e.target.value)}
                            placeholder={t('form.anotaciones_placeholder')}
                            rows={2}
                            className={`${controlClass} min-h-18`}
                            disabled={fieldDisabled}
                        />
                    </FormField>
                    <FormField
                        id="hc-medico"
                        label={t('form.medico_tratante')}
                        error={errors.medico_tratante}
                        className="min-w-0 sm:col-span-2"
                    >
                        <Input
                            id="hc-medico"
                            value={data.medico_tratante}
                            onChange={(e) => setData('medico_tratante', e.target.value)}
                            placeholder={t('form.medico_tratante_placeholder')}
                            className={controlClass}
                            disabled={fieldDisabled}
                        />
                    </FormField>
                </FormSection>
            </div>
        </FormModal>
        <ConsultaHistorialFloatingPanel
            open={hcPanelOpen && Boolean(selectedPacienteId)}
            onOpenChange={setHcPanelOpen}
            pacienteId={selectedPacienteId}
            pacienteNombre={selectedPacienteNombre}
        />
        </>
    );
}
