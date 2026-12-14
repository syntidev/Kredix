<script>
// Atras/Adelante: Inertia restaura la pantalla guardada en el historial sin pedirla al
// servidor, y puede estar vieja. Este aviso se arma al nivel del modulo para que lo vea
// el Show que se monta justo despues de ese popstate (ver refresco mas abajo)
let vieneDelHistorial = false;
let primerMontaje = true;
if (typeof window !== 'undefined') {
    window.addEventListener('popstate', () => {
        vieneDelHistorial = true;
    });
}
</script>

<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { ClipboardCheck, Crown, Download, Eye, FileText, MessageCircle, Pencil, Plus, Printer, Trash2, UserPlus, Zap } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import BackButton from '../../Components/BackButton.vue';
import ComprobanteLightbox from '../../Components/ComprobanteLightbox.vue';
import EtiquetaCompromiso from '../../Components/EtiquetaCompromiso.vue';
import ComisionableCheck from '../../Components/ComisionableCheck.vue';
import FechaCompromiso from '../../Components/FechaCompromiso.vue';
import FotosCasillas from '../../Components/FotosCasillas.vue';
import PhoneInput from '../../Components/PhoneInput.vue';
import { formatFecha } from '../../lib/formatFecha';
import { formatMoney } from '../../lib/formatMoney';
import { convertirHeicSiEsNecesario, MENSAJE_HEIC_FALLO } from '../../lib/convertirHeic';
import BiciAutocompletar from '../../Components/BiciAutocompletar.vue';
import PresetsServicio from '../../Components/PresetsServicio.vue';
import { forzarVerticalSiEsNecesario, comprimirImagenSiEsNecesario } from '../../lib/forzarVertical';

defineOptions({ layout: AppLayout });

const props = defineProps({
    ticket: { type: Object, required: true },
    siguienteTicketId: { type: Number, default: null },
    // mensajes rapidos de WhatsApp (unidad_lista, repuesto, danos, libre); null = sin cliente con telefono
    mensajesWhatsapp: { type: Object, default: null },
    mecanicos: { type: Array, required: true },
    empresaNombre: { type: String, default: 'Kredix' },
    ticketQrDataUri: { type: String, default: '' },
    // etiquetas de paquete y categoria desde config('taller') (fuente unica)
    etiquetas: { type: Object, required: true },
    maxFotos: { type: Number, required: true },
    // defecto, atajos y dias cerrados calculados en el servidor (config/taller.php)
    compromisoConfig: { type: Object, required: true },
    // interruptores de config/taller.php: { revision_tecnica, trabajo_tienda }
    funciones: { type: Object, required: true },
    // servicios rapidos [{nombre, monto}] de Configuracion > Taller
    presetsServicio: { type: Array, default: () => [] },
    // hoy (zona de la app): tope de la fecha del trabajo al cerrar
    hoy: { type: String, required: true },
});

// "Trabajo de la tienda" = ticket sin cliente: ahi no se muestra ni se registra ninguna cifra
const tieneCliente = computed(() => !!props.ticket.cliente);
const tieneMontoServicio = computed(() => tieneCliente.value && (!!props.ticket.tipo_servicio || Number(props.ticket.monto_servicio || 0) > 0));
// mismo criterio que TicketTaller::seCobra(): servicio siempre; armado viejo con cliente y monto
const seCobra = computed(() => props.ticket.tipo === 'servicio_cliente' || (tieneCliente.value && Number(props.ticket.monto_servicio || 0) > 0));
const ETIQUETA_TOTAL = { acumulado: 'Acumulado', pagado: 'Pagado', a_cuenta: 'A cuenta' };
const atendido = computed(() => props.ticket.estado === 'atendido');

// --- WhatsApp en cualquier estado: plantilla + texto editable; lo que se edite es lo
// que viaja en el enlace (telefono solo con digitos, texto codificado) ---
const PLANTILLAS_WHATSAPP = [
    { clave: 'unidad_lista', etiqueta: 'Unidad lista para retirar' },
    { clave: 'repuesto', etiqueta: 'Falta un repuesto / autorización' },
    { clave: 'danos', etiqueta: 'Detalle en la revisión' },
    { clave: 'libre', etiqueta: 'Mensaje libre' },
    // solo llega si el ticket tiene repuestos (el servidor no la manda sin ellos)
    { clave: 'presupuesto', etiqueta: 'Presupuesto de repuestos' },
];
const plantillasWhatsappDisponibles = computed(() => PLANTILLAS_WHATSAPP.filter((p) => props.mensajesWhatsapp?.[p.clave] !== undefined));
const avisandoWhatsapp = ref(false);
const plantillaWhatsapp = ref('unidad_lista');
const textoWhatsapp = ref('');

function elegirPlantillaWhatsapp(clave) {
    plantillaWhatsapp.value = clave;
    textoWhatsapp.value = props.mensajesWhatsapp[clave];
}

function abrirAvisoWhatsapp() {
    elegirPlantillaWhatsapp('unidad_lista');
    avisandoWhatsapp.value = true;
}

const waLink = computed(() => `https://wa.me/${(props.ticket.cliente?.telefono ?? '').replace(/\D/g, '')}?text=${encodeURIComponent(textoWhatsapp.value)}`);

// window.print() inline en el template (@click="window.print()") resolvia
// mal el global en el codigo compilado -> "Cannot read properties of
// undefined (reading 'print')" en produccion. Una funcion real evita
// cualquier ambiguedad de como el compilador de plantillas de Vue
// resuelve un global suelto en un handler inline -- sin iframe ni ventana
// externa, la misma pagina se imprime a si misma con el aislamiento CSS
// ya implementado (.ticket-print)
function imprimirTicket() {
    window.print();
}

// equivalente JS de Str::slug() -- copia local de la misma funcion en
// Clientes/Show.vue (no se toca ese archivo, prohibido en fases previas),
// solo para que la URL sea legible, el backend nunca confia en esto para
// resolver el ticket (usa {ticket} por id via route model binding)
const REGEX_DIACRITICOS = new RegExp(String.fromCharCode(91, 92, 117, 48, 51, 48, 48, 45, 92, 117, 48, 51, 54, 102, 93), 'g');

function slug(texto) {
    return texto
        .normalize('NFD')
        .replace(REGEX_DIACRITICOS, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

// mismo patron de PDF que Clientes/Show.vue: PWA standalone en iOS no
// expone ningun toolbar sobre el visor de PDF, unico mecanismo que invoca
// el share sheet nativo desde adentro es Web Share API con el PDF como File
const esIOS = /iPhone|iPad|iPod/.test(navigator.userAgent);

async function abrirPdfAtencion() {
    const nombreSlug = slug(props.ticket.bici_marca_modelo) || 'ticket';
    const url = `/taller/${props.ticket.id}/atencion-${nombreSlug}.pdf`;

    if (esIOS && navigator.canShare) {
        try {
            const blob = await (await fetch(url)).blob();
            const file = new File([blob], `atencion-${nombreSlug}.pdf`, { type: 'application/pdf' });
            if (navigator.canShare({ files: [file] })) {
                await navigator.share({ files: [file] });
                return;
            }
        } catch (error) {
            if (error.name === 'AbortError') return;
        }
    }

    window.open(url, '_blank', 'noopener');
}

function descargarPdfAtencion() {
    const nombreSlug = slug(props.ticket.bici_marca_modelo) || 'ticket';
    window.open(`/taller/${props.ticket.id}/atencion-${nombreSlug}.pdf?descargar=1`, '_blank', 'noopener');
}

const TIPO_SERVICIO_LABEL = props.etiquetas.paquetes;
const CATEGORIA_LABEL = props.etiquetas.categorias;

// --- edicion de campos basicos ---
const editando = ref(false);

const editForm = useForm({
    cliente_id: props.ticket.cliente?.id ?? null,
    motivo_ingreso: props.ticket.motivo_ingreso ?? '',
    bici_marca_modelo: props.ticket.bici_marca_modelo,
    categoria_bici: props.ticket.categoria_bici,
    talla_rin: props.ticket.talla_rin,
    es_electrica: props.ticket.es_electrica,
    tipo_servicio: props.ticket.tipo_servicio ?? 'basico',
    monto_servicio: props.ticket.monto_servicio,
    trabajo_tienda: !props.ticket.cliente,
    incluye_armado: props.ticket.incluye_armado,
    monto_armado: props.ticket.monto_armado,
    mecanico_id: props.ticket.mecanico_id,
    comisionable: props.ticket.comisionable ?? true,
    fecha_compromiso: props.ticket.fecha_compromiso,
});
const puedeIncluirArmado = computed(() => !editForm.trabajo_tienda && editForm.tipo_servicio !== 'armado');

// marcar "Trabajo de la tienda" quita el cliente y todo lo que lleva cifras
watch(() => editForm.trabajo_tienda, (marcado) => {
    if (!marcado) return;
    quitarCliente();
    editForm.incluye_armado = false;
    editForm.monto_armado = '';
});
watch(() => editForm.tipo_servicio, (tipo) => {
    if (tipo !== 'armado') return;
    editForm.incluye_armado = false;
    editForm.monto_armado = '';
});

// --- reasignar cliente (mismo patron de buscador que Taller/Nuevo.vue),
// preseleccionado con el cliente actual del ticket ---
const clienteSeleccionado = ref(props.ticket.cliente ?? null);
const busquedaCliente = ref('');
const resultadosCliente = ref([]);
let busquedaClienteTimeout = null;

function onBusquedaClienteInput() {
    clearTimeout(busquedaClienteTimeout);
    const texto = busquedaCliente.value.trim();
    if (texto.length < 2) {
        resultadosCliente.value = [];
        return;
    }
    busquedaClienteTimeout = setTimeout(async () => {
        try {
            const res = await fetch(`/clientes/buscar?q=${encodeURIComponent(texto)}`);
            resultadosCliente.value = res.ok ? await res.json() : [];
        } catch {
            resultadosCliente.value = [];
        }
    }, 300);
}

function elegirCliente(cliente) {
    clienteSeleccionado.value = cliente;
    editForm.cliente_id = cliente.id;
    busquedaCliente.value = '';
    resultadosCliente.value = [];
}

function quitarCliente() {
    clienteSeleccionado.value = null;
    editForm.cliente_id = null;
}

const creandoCliente = ref(false);
const nuevoClienteNombre = ref('');
const nuevoClienteTelefono = ref('');
const nuevoClienteError = ref('');
const guardandoCliente = ref(false);

function abrirCrearCliente() {
    creandoCliente.value = true;
    nuevoClienteNombre.value = busquedaCliente.value;
    nuevoClienteError.value = '';
}

function cancelarCrearCliente() {
    creandoCliente.value = false;
    nuevoClienteNombre.value = '';
    nuevoClienteTelefono.value = '';
    nuevoClienteError.value = '';
}

async function guardarClienteNuevo() {
    nuevoClienteError.value = '';
    guardandoCliente.value = true;
    try {
        const { data } = await axios.post('/clientes/rapido', {
            nombre: nuevoClienteNombre.value,
            telefono: nuevoClienteTelefono.value,
        });
        elegirCliente(data);
        creandoCliente.value = false;
        nuevoClienteNombre.value = '';
        nuevoClienteTelefono.value = '';
    } catch (error) {
        nuevoClienteError.value = error.response?.data?.errors?.nombre?.[0]
            ?? error.response?.data?.errors?.telefono?.[0]
            ?? 'No se pudo crear el cliente.';
    } finally {
        guardandoCliente.value = false;
    }
}

// --- eliminar ticket (soft-delete, mismo patron que MovimientoCuenta) ---
const eliminandoTicket = ref(false);
const motivoEliminacionTicket = ref('');
const eliminandoTicketProcesando = ref(false);

function confirmarEliminarTicket() {
    eliminandoTicket.value = true;
    motivoEliminacionTicket.value = '';
}

function cancelarEliminarTicket() {
    eliminandoTicket.value = false;
    motivoEliminacionTicket.value = '';
}

function doEliminarTicket() {
    eliminandoTicketProcesando.value = true;
    router.delete(`/taller/${props.ticket.id}`, {
        data: { motivo: motivoEliminacionTicket.value },
        onFinish: () => {
            eliminandoTicketProcesando.value = false;
        },
    });
}

// feedback visual de exito, generico y transitorio -- mismo texto breve que
// desaparece solo, usado por todas las acciones de guardar de esta pantalla
// (no existe un componente de toast en el resto del sistema; el patron ya
// establecido en Movimientos/Clientes es "el formulario se cierra o la
// lista se actualiza", pero aca varias acciones no tienen ese cambio visible
// por si solas -- ej. Trabajo realizado es un textarea que se ve igual antes
// y despues de guardar)
function mostrarMensaje(msgRef, texto, ms = 2500) {
    msgRef.value = texto;
    setTimeout(() => {
        if (msgRef.value === texto) msgRef.value = '';
    }, ms);
}

const exitoEdicion = ref('');

function guardarEdicion() {
    editForm.transform((datos) => (datos.trabajo_tienda
        ? { ...datos, cliente_id: null, tipo_servicio: null, monto_servicio: null, incluye_armado: false, monto_armado: null }
        : datos)).put(`/taller/${props.ticket.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            editando.value = false;
            mostrarMensaje(exitoEdicion, 'Datos del ticket actualizados.');
        },
    });
}

// --- repuestos ---
const sugerenciasRepuesto = ref([]);
let sugerenciasRepuestoTimeout = null;
const exitoRepuesto = ref('');
const errorRepuesto = ref('');

const totalRepuestos = computed(() => props.ticket.repuestos.reduce((acc, r) => acc + Number(r.cantidad) * Number(r.precio || 0), 0));
// monto_servicio y monto_armado son null cuando no aplican: suman 0
const totalTicket = computed(() => totalRepuestos.value + Number(props.ticket.monto_servicio || 0) + Number(props.ticket.monto_armado || 0));

const repuestoForm = useForm({ producto: '', cantidad: 1, precio: '' });

function buscarSugerenciasRepuesto() {
    clearTimeout(sugerenciasRepuestoTimeout);
    const texto = repuestoForm.producto.trim();
    if (texto.length < 2) {
        sugerenciasRepuesto.value = [];
        return;
    }
    sugerenciasRepuestoTimeout = setTimeout(async () => {
        try {
            const res = await fetch(`/productos?q=${encodeURIComponent(texto)}`);
            sugerenciasRepuesto.value = res.ok ? await res.json() : [];
        } catch {
            sugerenciasRepuesto.value = [];
        }
    }, 250);
}

function elegirSugerenciaRepuesto(nombre) {
    repuestoForm.producto = nombre;
    sugerenciasRepuesto.value = [];
}

function agregarRepuesto() {
    // en trabajo de la tienda el repuesto se registra sin cifras
    repuestoForm.transform((datos) => (tieneCliente.value ? datos : { ...datos, precio: null })).post(`/taller/${props.ticket.id}/repuestos`, {
        preserveScroll: true,
        onSuccess: () => {
            repuestoForm.reset();
            mostrarMensaje(exitoRepuesto, 'Repuesto agregado.');
        },
        onError: () => mostrarMensaje(errorRepuesto, 'No se pudo agregar el repuesto.'),
    });
}

function eliminarRepuesto(repuesto) {
    router.delete(`/taller/${props.ticket.id}/repuestos/${repuesto.id}`, {
        preserveScroll: true,
        onSuccess: () => mostrarMensaje(exitoRepuesto, 'Repuesto eliminado.'),
        onError: () => mostrarMensaje(errorRepuesto, 'No se pudo eliminar el repuesto.'),
    });
}

// --- texto para el cliente: compuerta unica (a mano, automatico o IA) ---
// borrador = no se imprime; aprobado = lo vio y guardo una persona;
// desactualizado = la revision cambio despues de aprobar (tampoco se imprime)
const textoCliente = computed(() => props.ticket.texto_cliente);
const textoForm = useForm({ trabajo_realizado: props.ticket.trabajo_realizado ?? '' });
const editandoTexto = ref(false);
const procesandoTexto = ref(false);
const exitoTexto = ref('');
const errorTexto = ref('');
// aprobado se lee; borrador, desactualizado o vacio se editan directo
const mostrarEditor = computed(() => editandoTexto.value || textoCliente.value.estado !== 'aprobado');
const ORIGEN_LABEL = { manual: 'escrito a mano', automatico: 'armado desde la revisión', ia: 'redactado por la IA' };

watch(() => props.ticket.trabajo_realizado, (texto) => {
    if (!editandoTexto.value) textoForm.trabajo_realizado = texto ?? '';
});

// guardar es aprobar: una persona lo vio. Inertia no devuelve promesa,
// onFinish es su "finally" y libera el bloqueo siempre
function guardarTexto() {
    procesandoTexto.value = true;
    errorTexto.value = '';
    textoForm.patch(`/taller/${props.ticket.id}/trabajo-realizado`, {
        preserveScroll: true,
        onSuccess: () => {
            editandoTexto.value = false;
            mostrarMensaje(exitoTexto, 'Texto aprobado: ya sale en el PDF.');
        },
        onFinish: () => (procesandoTexto.value = false),
    });
}

function generarTexto(fuente) {
    procesandoTexto.value = true;
    errorTexto.value = '';
    router.post(`/taller/${props.ticket.id}/texto-cliente/generar`, { fuente }, {
        preserveScroll: true,
        onSuccess: () => (editandoTexto.value = false),
        onError: () => (errorTexto.value = 'No se pudo armar el texto. Intenta de nuevo.'),
        onFinish: () => (procesandoTexto.value = false),
    });
}

function pedirTextoIa() {
    procesandoTexto.value = true;
    errorTexto.value = '';
    router.post(`/taller/${props.ticket.id}/informe/reintentar`, {}, {
        preserveScroll: true,
        onError: () => (errorTexto.value = 'No se pudo pedir el texto a la IA. Intenta de nuevo.'),
        onFinish: () => (procesandoTexto.value = false),
    });
}

// una bici sugerida rellena categoria, rin y electrica del formulario de edicion
function elegirBici(b) {
    editForm.categoria_bici = b.categoria_bici ?? '';
    editForm.talla_rin = b.talla_rin ?? '';
    editForm.es_electrica = !!b.es_electrica;
}

// el chip SUMA su monto a Servicio y agrega su nombre al borrador de trabajo realizado (no se guarda solo)
function sumarPreset(preset) {
    editForm.monto_servicio = Math.round(((Number(editForm.monto_servicio) || 0) + Number(preset.monto)) * 100) / 100;
    if (!textoForm.trabajo_realizado.includes(preset.nombre)) {
        textoForm.trabajo_realizado = [textoForm.trabajo_realizado.trim(), preset.nombre].filter(Boolean).join(', ');
        editandoTexto.value = true;
    }
}

// nota interna del tecnico -> al borrador editable; no se guarda hasta tocar Guardar
function usarNota(nota) {
    textoForm.trabajo_realizado = [textoForm.trabajo_realizado.trim(), nota.trim()].filter(Boolean).join(' ');
    editandoTexto.value = true;
    mostrarMensaje(exitoTexto, 'Nota copiada al texto. Revísalo y guárdalo para aprobarlo.');
}

// el PDF real con lo que hay en el cuadro, marcado BORRADOR
function vistaPrevia() {
    const nombreSlug = slug(props.ticket.bici_marca_modelo) || 'ticket';
    const texto = encodeURIComponent(textoForm.trabajo_realizado ?? '');
    window.open(`/taller/${props.ticket.id}/atencion-${nombreSlug}.pdf?vista_previa=1&texto=${texto}`, '_blank', 'noopener');
}

// IA redactando: recarga solo el ticket cada 15 s, maximo 10 min
const RECARGA_MS = 15000;
const RECARGAS_MAX = 40;
let recargaInforme = null;
watch(() => textoCliente.value.ia?.estado, (estado) => {
    clearInterval(recargaInforme);
    if (estado !== 'pendiente') return;
    let recargas = 0;
    recargaInforme = setInterval(() => {
        if (++recargas > RECARGAS_MAX) return clearInterval(recargaInforme);
        router.reload({ only: ['ticket'] });
    }, RECARGA_MS);
}, { immediate: true });
onUnmounted(() => clearInterval(recargaInforme));

// --- refresco de los datos del ticket en el celular: al volver con Atras/Adelante y al
// volver la app o la pestana tras >= 20 s oculta. Solo las props necesarias; nunca con
// cambios sin guardar (se avisa con una linea) ni con una peticion en curso ---
const OCULTA_MIN_MS = 20000;
const PROPS_REFRESCO = ['ticket', 'mensajesWhatsapp', 'siguienteTicketId'];
const hayNovedad = ref(false);
let recargando = false;
let visitasEnCurso = 0;
let ocultaDesde = null;
let quitarInicio = null;
let quitarFin = null;

const hayCambiosSinGuardar = computed(() => textoForm.trabajo_realizado !== (props.ticket.trabajo_realizado ?? '')
    || editando.value
    || repuestoForm.isDirty
    || motivoEliminacionTicket.value !== ''
    || (avisandoWhatsapp.value && textoWhatsapp.value !== (props.mensajesWhatsapp?.[plantillaWhatsapp.value] ?? '')));

function recargarDatos() {
    if (recargando) return;
    recargando = true;
    hayNovedad.value = false;
    router.reload({ only: PROPS_REFRESCO, preserveScroll: true, onFinish: () => { recargando = false; } });
}

function refrescar() {
    if (recargando || visitasEnCurso > 0 || procesandoTexto.value || repuestoForm.processing || editForm.processing) return;
    if (hayCambiosSinGuardar.value) {
        hayNovedad.value = true;
        return;
    }
    recargarDatos();
}

// al terminar de guardar o descartar, si quedo una novedad pendiente se aplica
watch(hayCambiosSinGuardar, (sucio) => {
    if (!sucio && hayNovedad.value) refrescar();
});

function alCambiarVisibilidad() {
    if (document.visibilityState === 'hidden') {
        ocultaDesde = Date.now();
        return;
    }
    if (ocultaDesde !== null && Date.now() - ocultaDesde >= OCULTA_MIN_MS) refrescar();
    ocultaDesde = null;
}

function alMostrarPagina(evento) {
    if (evento.persisted) refrescar();
}

onMounted(() => {
    const navegacion = performance.getEntriesByType('navigation')[0];
    if (vieneDelHistorial || (primerMontaje && navegacion?.type === 'back_forward')) refrescar();
    vieneDelHistorial = false;
    primerMontaje = false;

    document.addEventListener('visibilitychange', alCambiarVisibilidad);
    window.addEventListener('pageshow', alMostrarPagina);
    quitarInicio = router.on('start', () => { visitasEnCurso++; });
    quitarFin = router.on('finish', () => { visitasEnCurso = Math.max(0, visitasEnCurso - 1); });
});
onUnmounted(() => {
    document.removeEventListener('visibilitychange', alCambiarVisibilidad);
    window.removeEventListener('pageshow', alMostrarPagina);
    quitarInicio?.();
    quitarFin?.();
});

// --- fotos: casillas con tope por coleccion (entrada / salida) ---
// etapa no vacia = bloqueado desde el primer toque, antes de la conversion: un
// segundo toque durante ella subia otra foto
const fotosEstado = reactive({
    entrada: { etapa: '', error: '', exito: '' },
    salida: { etapa: '', error: '', exito: '' },
});

// HEIC -> horizontal a vertical -> compresion, igual que al crear el ticket
async function prepararFoto(raw) {
    const convertido = await convertirHeicSiEsNecesario(raw);
    if (convertido === null) return null;
    return comprimirImagenSiEsNecesario(await forzarVerticalSiEsNecesario(convertido));
}

function avisarFoto(coleccion, texto) {
    fotosEstado[coleccion].exito = texto;
    setTimeout(() => {
        if (fotosEstado[coleccion].exito === texto) fotosEstado[coleccion].exito = '';
    }, 2500);
}

async function enviarFoto(coleccion, raw, url, campo, mensaje) {
    const e = fotosEstado[coleccion];
    if (e.etapa) return;
    e.etapa = 'Procesando foto…';
    e.error = '';
    let lista = null;
    try {
        lista = await prepararFoto(raw);
    } catch {
        lista = null;
    }
    if (!lista) {
        e.error = MENSAJE_HEIC_FALLO;
        e.etapa = '';
        return;
    }
    e.etapa = 'Subiendo…';
    router.post(url, { [campo]: campo === 'fotos' ? [lista] : lista }, {
        preserveScroll: true,
        forceFormData: true,
        onSuccess: () => avisarFoto(coleccion, mensaje),
        onError: (errors) => (e.error = errors.fotos ?? errors['fotos.0'] ?? errors.foto ?? 'No se pudo subir la foto. Intenta de nuevo.'),
        onFinish: () => (e.etapa = ''),
    });
}

function agregarFoto(coleccion, archivo) {
    enviarFoto(coleccion, archivo, `/taller/${props.ticket.id}/fotos/${coleccion}`, 'fotos', 'Foto subida.');
}

function reemplazarFoto(coleccion, foto, _indice, archivo) {
    enviarFoto(coleccion, archivo, `/taller/${props.ticket.id}/fotos/${coleccion}/${foto.id}/reemplazar`, 'foto', 'Foto reemplazada.');
}

function eliminarFoto(coleccion, foto) {
    const e = fotosEstado[coleccion];
    if (e.etapa || !window.confirm('¿Borrar esta foto? Queda registrado quién la borró y cuándo.')) return;
    e.etapa = 'Borrando…';
    e.error = '';
    router.delete(`/taller/${props.ticket.id}/fotos/${coleccion}/${foto.id}`, {
        preserveScroll: true,
        onSuccess: () => avisarFoto(coleccion, 'Foto borrada.'),
        onError: () => (e.error = 'No se pudo borrar la foto. Intenta de nuevo.'),
        onFinish: () => (e.etapa = ''),
    });
}

// --- modal de fotos: mismo componente ya usado para comprobantes en
// Credito/Movimientos (ComprobanteLightbox), en modo carrusel ---
const fotoModalUrls = ref([]);
const fotoModalIndice = ref(0);

function abrirFoto(fotos, index) {
    fotoModalUrls.value = fotos.map((f) => f.url);
    fotoModalIndice.value = index;
}

// --- marcar atendido ---
const errorAtendido = ref('');
// null = el operador aun no eligio -- decision explicita, sin default
// silencioso. Solo aplica si el ticket se cobra (servicio, o armado con cliente
// y monto); un armado sin cliente o sin monto no genera cargo
const pagadoEnTaller = ref(null);

// texto que no saldra en el PDF (borrador, desactualizado o el borrador que
// armaria el propio cierre): cerrar asi pide confirmar, en pantalla y en el servidor
const textoPendiente = computed(() => ['borrador', 'desactualizado'].includes(textoCliente.value.estado)
    || (!props.ticket.trabajo_realizado?.trim() && !!props.ticket.revision));
const confirmandoCierre = ref(false);
// sin foto de entrada se puede cerrar, pero pidiendo confirmar (y queda en el registro)
const confirmandoSinFoto = ref(false);
let confirmacionGuardada = null;
// fecha real del trabajo (solo fecha): por defecto hoy; el servidor la valida (ni futura ni anterior a la creacion)
const fechaTrabajo = ref(props.hoy);

// "Trabajo terminado" sin cerrar: cuenta para la comision del tecnico en esa fecha; el ticket sigue En proceso
const fechaTerminado = ref(props.ticket.trabajado_en ?? props.hoy);
const procesandoTerminado = ref(false);
const errorTerminado = ref('');
function guardarTerminado(fecha) {
    errorTerminado.value = '';
    procesandoTerminado.value = true;
    router.patch(`/taller/${props.ticket.id}/trabajo-terminado`, fecha ? { fecha_trabajo: fecha } : {}, {
        preserveScroll: true,
        onError: (errors) => { errorTerminado.value = errors.fecha_trabajo ?? 'No se pudo guardar.'; },
        onFinish: () => { procesandoTerminado.value = false; },
    });
}
const etiquetaTerminado = computed(() => (props.ticket.trabajado_en && !atendido.value
    ? `Trabajo terminado · sin cerrar · ${formatFecha(props.ticket.trabajado_en).slice(0, 5)}`
    : null));

// confirmacion: null | 'aprobar' (aprueba con quien cierra) | 'sin_texto'
function marcarAtendido(confirmacion = null, sinFotoConfirmada = false) {
    errorAtendido.value = '';
    if (textoPendiente.value && !confirmacion) {
        confirmandoCierre.value = true;
        return;
    }
    if (faltaFotoEntrada.value && !sinFotoConfirmada) {
        confirmacionGuardada = confirmacion;
        confirmandoCierre.value = false;
        confirmandoSinFoto.value = true;
        return;
    }
    router.patch(`/taller/${props.ticket.id}/marcar-atendido`, {
        ...(seCobra.value ? { pagado_en_taller: pagadoEnTaller.value } : {}),
        ...(confirmacion ? { texto_cliente: confirmacion } : {}),
        ...(faltaFotoEntrada.value ? { confirmar_sin_foto: true } : {}),
        // con trabajo terminado marcado la fecha de conteo ya es esa: no se manda otra
        ...(props.ticket.trabajado_en ? {} : { fecha_trabajo: fechaTrabajo.value }),
    }, {
        preserveScroll: true,
        // el cierre puede dejar o aprobar un borrador armado desde la revision -- reflejarlo en el cuadro
        onSuccess: () => {
            confirmandoCierre.value = false;
            confirmandoSinFoto.value = false;
            textoForm.trabajo_realizado = props.ticket.trabajo_realizado ?? '';
        },
        onError: (errors) => {
            if (errors.texto_cliente) {
                confirmandoCierre.value = true;
                return;
            }
            confirmandoSinFoto.value = false;
            errorAtendido.value = errors.trabajo_realizado ?? errors.fotos_entrada ?? errors.fotos_salida ?? errors.pagado_en_taller ?? errors.fecha_trabajo ?? 'No se pudo marcar como atendido.';
        },
    });
}

const faltaFotoEntrada = computed(() => props.ticket.fotos_entrada.length === 0);
// revision con al menos 1 accion basta: el backend genera el texto al cerrar
const faltaTrabajoRealizado = computed(() => !props.ticket.trabajo_realizado?.trim() && !props.ticket.revision);
// no bloquea el cierre, pero se avisa: ese texto no sale en el PDF
const avisoTextoCliente = computed(() => ({
    borrador: 'El texto para el cliente está en borrador: no saldrá en el PDF hasta que alguien lo apruebe.',
    desactualizado: 'La revisión cambió después de aprobar el texto para el cliente: no saldrá en el PDF hasta que lo revises y lo guardes de nuevo.',
}[textoCliente.value.estado] ?? ''));
const faltaPagoElegido = computed(() => seCobra.value && pagadoEnTaller.value === null);
// la foto de entrada ya no bloquea (solo pide confirmar); lo obligatorio es el texto y la respuesta de pago
const puedeMarcarAtendido = computed(() => !faltaTrabajoRealizado.value && !faltaPagoElegido.value);
// el texto escrito en el cuadro solo cuenta cuando se guarda
const textoSinGuardar = computed(() => !!textoForm.trabajo_realizado?.trim() && textoForm.trabajo_realizado !== (props.ticket.trabajo_realizado ?? ''));

// una linea por requisito de cierre: estado 'ok' (cumplido), 'falta' (obligatorio pendiente) u 'opcional'
const checklistCierre = computed(() => [
    {
        clave: 'texto',
        texto: 'Texto del trabajo realizado',
        estado: faltaTrabajoRealizado.value ? 'falta' : 'ok',
        nota: faltaTrabajoRealizado.value ? (textoSinGuardar.value ? 'escrito, falta pulsar Guardar' : 'escríbelo y guárdalo, o haz la revisión técnica') : '',
    },
    {
        clave: 'foto',
        texto: 'Foto de entrada',
        estado: faltaFotoEntrada.value ? 'opcional' : 'ok',
        nota: faltaFotoEntrada.value ? 'opcional: sin foto se pedirá confirmar' : '',
    },
    ...(seCobra.value ? [{
        clave: 'pago',
        texto: '¿Se pagó en el momento?',
        estado: faltaPagoElegido.value ? 'falta' : 'ok',
        nota: faltaPagoElegido.value ? 'elige Sí o No' : '',
    }] : []),
]);
const itemsFaltantesParaCerrar = computed(() => checklistCierre.value.filter((i) => i.estado === 'falta').map((i) => i.texto));

// indicador de cobro de un ticket atendido (ambar = el cliente aun debe; verde = cobrado o pagado en el taller)
const cobroUi = computed(() => {
    const c = props.ticket.cobro;
    if (!c) return null;
    if (c.estado === 'por_cobrar') return { clase: 'bg-amber-100 text-amber-800', punto: 'bg-amber-500', texto: `A CUENTA · el cliente debe ${formatMoney(c.saldo)}` };
    return { clase: 'bg-green-100 text-green-700', punto: 'bg-green-500', texto: c.estado === 'cobrado' ? 'Cobrado' : 'PAGADO' };
});
</script>

<template>
    <Head :title="`Ticket #${ticket.id} — Taller`" />

    <div class="mx-auto flex max-w-3xl flex-col gap-4">
        <div class="flex items-center justify-between gap-2">
            <BackButton href="/taller" label="Taller" />
            <Link
                v-if="siguienteTicketId"
                :href="`/taller/${siguienteTicketId}`"
                class="inline-flex min-h-11 w-fit items-center justify-center gap-1.5 self-start rounded-lg bg-abono-bg px-4 text-sm font-medium text-abono-text shadow-card active:opacity-80"
            >
                Siguiente
                <span aria-hidden="true">→</span>
            </Link>
            <span
                v-else
                class="inline-flex min-h-11 w-fit cursor-not-allowed items-center justify-center gap-1.5 self-start rounded-lg bg-abono-bg px-4 text-sm font-medium text-abono-text opacity-40"
            >
                Siguiente
                <span aria-hidden="true">→</span>
            </span>
        </div>

        <div class="flex items-center justify-between">
            <h1 class="text-xl font-semibold text-kredix-negro">
                Ticket #{{ ticket.id }}
                <span v-if="ticket.tipo_servicio === 'vip'" class="ml-1 inline-flex items-center gap-0.5 rounded-full bg-purple-100 px-2 py-0.5 text-xs font-semibold text-purple-700">
                    <Crown :size="12" />
                    VIP
                </span>
                <span
                    class="ml-2 rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="atendido ? 'bg-green-100 text-green-700' : 'bg-orange-100 text-orange-700'"
                >
                    {{ atendido ? 'Atendido' : 'En proceso' }}
                </span>
                <span v-if="etiquetaTerminado" class="ml-2 inline-flex items-center gap-1 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-semibold text-sky-800" data-trabajo-terminado-etiqueta>
                    <span class="h-2 w-2 rounded-full bg-sky-500"></span>
                    {{ etiquetaTerminado }}
                </span>
                <span v-if="cobroUi" class="ml-2 inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-semibold" :class="cobroUi.clase" data-cobro>
                    <span class="h-2 w-2 rounded-full" :class="cobroUi.punto"></span>
                    {{ cobroUi.texto }}
                </span>
            </h1>
            <div class="flex flex-wrap items-center gap-2">
                <button
                    v-if="!atendido"
                    type="button"
                    class="min-h-11 rounded-lg bg-green-600 px-4 text-sm font-semibold text-white disabled:opacity-60"
                    :disabled="!puedeMarcarAtendido"
                    :title="!puedeMarcarAtendido ? 'Falta: ' + itemsFaltantesParaCerrar.join(', ') : ''"
                    @click="marcarAtendido()"
                >
                    Marcar como atendido
                </button>
                <button type="button" title="Imprimir ticket" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="imprimirTicket">
                    <Printer :size="18" />
                </button>
                <button type="button" title="Ver/compartir PDF de atencion" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="abrirPdfAtencion">
                    <FileText :size="18" />
                </button>
                <button type="button" title="Descargar PDF de atencion" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="descargarPdfAtencion">
                    <Download :size="18" />
                </button>
                <button type="button" title="Eliminar ticket" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-rojo active:bg-gray-100" @click="confirmarEliminarTicket">
                    <Trash2 :size="18" />
                </button>
            </div>
        </div>
        <p v-if="errorAtendido" class="text-sm text-kredix-rojo">{{ errorAtendido }}</p>

        <p v-if="hayNovedad" class="text-xs text-kredix-gris">
            Hay cambios nuevos en este ticket.
            <button type="button" class="font-medium underline" @click="recargarDatos">Actualizar</button>
        </p>

        <!-- WhatsApp en cualquier estado; el trabajo de la tienda (sin cliente) no lleva boton -->
        <div v-if="tieneCliente && !avisandoWhatsapp" class="flex flex-col gap-1">
            <button
                type="button"
                class="flex min-h-11 w-fit items-center gap-1.5 rounded-lg border border-green-600 px-4 text-sm font-medium text-green-700 active:bg-green-50 disabled:cursor-not-allowed disabled:opacity-50"
                :disabled="!mensajesWhatsapp"
                @click="abrirAvisoWhatsapp"
            >
                <MessageCircle :size="16" />
                Avisar por WhatsApp
            </button>
            <p v-if="!mensajesWhatsapp" class="text-sm text-kredix-gris">El cliente no tiene teléfono registrado</p>
        </div>
        <div v-if="mensajesWhatsapp && avisandoWhatsapp" class="flex flex-col gap-2 rounded-xl border border-green-600 bg-white p-3">
            <label for="plantilla-whatsapp" class="text-sm font-medium text-kredix-negro">Mensaje para {{ ticket.cliente.nombre }}</label>
            <select
                id="plantilla-whatsapp"
                :value="plantillaWhatsapp"
                class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                @change="elegirPlantillaWhatsapp($event.target.value)"
            >
                <option v-for="p in plantillasWhatsappDisponibles" :key="p.clave" :value="p.clave">{{ p.etiqueta }}</option>
            </select>
            <label for="texto-whatsapp" class="text-sm text-kredix-gris">Puedes editar el texto antes de enviar</label>
            <textarea
                id="texto-whatsapp"
                v-model="textoWhatsapp"
                rows="6"
                class="rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
            ></textarea>
            <div class="flex gap-2">
                <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="avisandoWhatsapp = false">Cancelar</button>
                <a
                    :href="waLink"
                    target="_blank"
                    rel="noopener"
                    class="flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-lg bg-green-600 text-sm font-semibold text-white"
                    :class="textoWhatsapp.trim() ? '' : 'pointer-events-none opacity-50'"
                    @click="avisandoWhatsapp = false"
                >
                    <MessageCircle :size="16" />
                    Abrir WhatsApp
                </a>
            </div>
        </div>

        <Link
            v-if="funciones.revision_tecnica"
            :href="`/taller/${ticket.id}/revision`"
            class="flex min-h-14 items-center justify-center gap-2 rounded-xl bg-blue-600 px-4 text-base font-semibold text-white shadow-card active:opacity-80"
        >
            <ClipboardCheck :size="20" />
            Revision tecnica
        </Link>

        <div v-if="!atendido && seCobra" class="flex flex-col gap-1 rounded-xl border border-gray-200 bg-white p-3">
            <label class="text-sm font-medium text-kredix-negro">¿Se pago en el momento?</label>
            <div class="flex gap-2">
                <label class="flex min-h-11 flex-1 items-center justify-center gap-2 rounded-lg border text-sm font-medium" :class="pagadoEnTaller === true ? 'border-green-600 bg-green-50 text-green-700' : 'border-gray-300 text-kredix-negro'">
                    <input v-model="pagadoEnTaller" type="radio" :value="true" class="h-4 w-4" />
                    Si, ya se cobro
                </label>
                <label class="flex min-h-11 flex-1 items-center justify-center gap-2 rounded-lg border text-sm font-medium" :class="pagadoEnTaller === false ? 'border-kredix-rojo bg-red-50 text-kredix-rojo' : 'border-gray-300 text-kredix-negro'">
                    <input v-model="pagadoEnTaller" type="radio" :value="false" class="h-4 w-4" />
                    No, queda a credito
                </label>
            </div>
            <p v-if="pagadoEnTaller === false" class="text-xs text-kredix-gris">Se generara un cargo automatico en Credito por el total del ticket.</p>
        </div>

        <div v-if="!atendido" class="flex flex-col gap-2 rounded-xl border border-sky-200 bg-sky-50 p-3" data-trabajo-terminado>
            <p class="text-sm font-medium text-sky-900">Trabajo terminado <span class="font-normal">(el ticket sigue En proceso; cuenta para la comisión del técnico)</span></p>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-end">
                <div class="flex flex-col gap-1">
                    <label for="fecha-terminado" class="text-xs text-sky-900">Fecha del trabajo</label>
                    <input id="fecha-terminado" v-model="fechaTerminado" type="date" :min="ticket.created_at" :max="hoy" class="min-h-11 w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none sm:w-56" />
                </div>
                <button type="button" class="min-h-11 rounded-lg bg-sky-700 px-4 text-sm font-semibold text-white disabled:opacity-60" :disabled="procesandoTerminado || !fechaTerminado" @click="guardarTerminado(fechaTerminado)">
                    {{ ticket.trabajado_en ? 'Cambiar fecha' : 'Marcar trabajo terminado' }}
                </button>
                <button v-if="ticket.trabajado_en" type="button" class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-kredix-negro active:bg-gray-100 disabled:opacity-60" :disabled="procesandoTerminado" @click="guardarTerminado(null)">
                    Desmarcar
                </button>
            </div>
            <p v-if="errorTerminado" class="text-sm text-kredix-rojo">{{ errorTerminado }}</p>
        </div>

        <div v-if="!atendido" class="flex flex-col gap-3 rounded-xl border border-gray-200 bg-white p-3" data-cierre>
            <ul class="flex flex-col gap-1" aria-label="Requisitos para cerrar el ticket" data-checklist-cierre>
                <li v-for="i in checklistCierre" :key="i.clave" class="flex flex-wrap items-baseline gap-x-2 text-sm" :data-estado="i.estado">
                    <span
                        class="inline-flex h-5 w-5 shrink-0 items-center justify-center self-center rounded-full text-xs font-bold"
                        :class="i.estado === 'ok' ? 'bg-green-100 text-green-700' : i.estado === 'falta' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-kredix-gris'"
                        aria-hidden="true"
                    >{{ i.estado === 'ok' ? '✓' : i.estado === 'falta' ? '!' : '○' }}</span>
                    <span class="font-medium text-kredix-negro">{{ i.texto }}</span>
                    <span v-if="i.nota" class="text-xs text-kredix-gris">{{ i.nota }}</span>
                </li>
            </ul>
            <div class="flex flex-col gap-1">
                <label for="fecha-trabajo" class="text-sm font-medium text-kredix-negro">Fecha del trabajo</label>
                <input v-if="ticket.trabajado_en" id="fecha-trabajo" :value="ticket.trabajado_en" type="date" disabled class="min-h-11 w-full rounded-lg border border-gray-300 bg-gray-50 px-3 text-base text-kredix-gris sm:w-56" />
                <input v-else id="fecha-trabajo" v-model="fechaTrabajo" type="date" :min="ticket.created_at" :max="hoy" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none sm:w-56" />
                <p v-if="ticket.trabajado_en" class="text-xs text-kredix-gris" data-ya-contado>Ya contado para el técnico el {{ formatFecha(ticket.trabajado_en).slice(0, 5) }}</p>
                <p v-else class="text-xs text-kredix-gris">Cuenta para la semana del técnico. Si no fue hoy, cámbiala antes de cerrar.</p>
            </div>
        </div>
        <p v-if="avisoTextoCliente && !confirmandoCierre" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{{ avisoTextoCliente }}</p>

        <div v-if="confirmandoSinFoto && !atendido" role="alertdialog" aria-labelledby="aviso-sin-foto" class="flex flex-col gap-3 rounded-xl border-2 border-amber-400 bg-amber-50 p-4" data-confirmar-sin-foto>
            <p id="aviso-sin-foto" class="font-semibold text-amber-900">Cerrar sin foto de entrada</p>
            <p class="text-sm text-amber-800">Este ticket no tiene foto de entrada. Puedes cerrarlo igual; quedará anotado en el registro.</p>
            <div class="flex flex-col gap-2 sm:flex-row">
                <button type="button" class="min-h-11 flex-1 rounded-lg bg-green-600 px-4 text-sm font-semibold text-white" @click="marcarAtendido(confirmacionGuardada, true)">
                    Cerrar sin foto
                </button>
                <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="confirmandoSinFoto = false">
                    Cancelar
                </button>
            </div>
        </div>

        <div v-if="confirmandoCierre && !atendido" role="alertdialog" aria-labelledby="aviso-cierre" class="flex flex-col gap-3 rounded-xl border-2 border-amber-400 bg-amber-50 p-4">
            <p id="aviso-cierre" class="font-semibold text-amber-900">El cliente recibirá el informe SIN el texto de trabajo realizado</p>
            <p class="text-sm text-amber-800">{{ avisoTextoCliente || 'El texto armado desde la revisión quedará en borrador y no saldrá en el PDF.' }}</p>
            <div class="flex flex-col gap-2 sm:flex-row">
                <button type="button" class="min-h-11 flex-1 rounded-lg bg-green-600 px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50" :disabled="!puedeMarcarAtendido" @click="marcarAtendido('aprobar')">
                    Aprobar y cerrar
                </button>
                <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 bg-white px-4 text-sm font-medium text-kredix-negro active:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50" :disabled="!puedeMarcarAtendido" @click="marcarAtendido('sin_texto')">
                    Cerrar sin texto
                </button>
            </div>
        </div>

        <div class="flex flex-col gap-4 rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
            <div class="flex items-center justify-between">
                <h2 class="font-medium text-kredix-negro">Datos del ticket</h2>
                <button v-if="!editando" type="button" title="Editar" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="editando = true">
                    <Pencil :size="16" />
                </button>
            </div>

            <template v-if="!editando">
                <p class="text-sm text-kredix-gris">
                    {{ ticket.cliente?.nombre ?? 'Trabajo de la tienda' }} · {{ formatFecha(ticket.created_at) }}
                </p>
                <div v-if="tieneCliente || ticket.motivo_ingreso" class="flex flex-col gap-1">
                    <p class="text-sm font-medium text-kredix-negro">{{ tieneCliente ? 'Motivo de ingreso' : 'Trabajo a realizar' }}</p>
                    <p class="text-sm text-kredix-gris">{{ ticket.motivo_ingreso || '-' }}</p>
                </div>
                <p class="text-sm text-kredix-negro">
                    {{ ticket.bici_marca_modelo }}
                    <span v-if="CATEGORIA_LABEL[ticket.categoria_bici]">· {{ CATEGORIA_LABEL[ticket.categoria_bici] }}</span>
                    <span v-if="ticket.talla_rin">· Rin {{ ticket.talla_rin }}</span>
                    <span v-if="ticket.es_electrica">· E-bike</span>
                </p>
                <p v-if="tieneMontoServicio" class="text-sm text-kredix-negro">
                    {{ ticket.tipo_servicio ? (TIPO_SERVICIO_LABEL[ticket.tipo_servicio] ?? ticket.tipo_servicio) : 'Servicio de armado' }} — {{ formatMoney(ticket.monto_servicio) }}
                </p>
                <p v-if="ticket.incluye_armado" class="flex items-center gap-2 text-sm text-kredix-negro">
                    <span class="rounded bg-black px-1.5 py-0.5 text-xs font-bold text-white">+ ARMADO</span>
                    <span v-if="Number(ticket.monto_armado) > 0">{{ formatMoney(ticket.monto_armado) }}</span>
                </p>
                <p v-if="ticket.tipo_servicio === 'vip' && ticket.domicilio_direccion" class="text-sm text-kredix-negro">
                    <span class="font-medium">Domicilio:</span> {{ ticket.domicilio_direccion }}
                </p>
                <p class="text-sm text-kredix-gris">Mecanico: {{ ticket.mecanico?.name }} · Registrado por: {{ ticket.registrado_por?.name }}</p>
                <p class="flex flex-wrap items-center gap-2 text-sm text-kredix-negro">
                    <span class="font-medium">Entrega:</span>
                    <EtiquetaCompromiso :compromiso="ticket.compromiso" />
                    <span v-if="ticket.fecha_compromiso" class="text-kredix-gris">{{ formatFecha(ticket.fecha_compromiso) }}</span>
                </p>

                <div v-if="ticket.revision" class="flex flex-col gap-2">
                    <p class="text-sm font-medium text-kredix-negro">Revision tecnica</p>
                    <div v-for="i in ticket.revision.intervenidos" :key="'i' + i.componente" class="rounded-lg bg-blue-50 p-2 text-sm text-blue-800">
                        <span class="font-medium">{{ i.componente }}:</span> {{ i.acciones.join(', ') }}
                    </div>
                    <div v-for="r in ticket.revision.recomendados" :key="'r' + r.componente" class="rounded-lg bg-amber-50 p-2 text-sm text-amber-800">
                        <span class="font-medium">{{ r.componente }}:</span> se recomienda cambio<span v-if="r.motivos.length"> ({{ r.motivos.join(', ') }})</span>
                        <div v-if="r.nota" class="mt-2 flex flex-col gap-2 rounded-md border border-amber-200 bg-white p-2 text-kredix-negro">
                            <p><span class="text-xs font-semibold uppercase text-kredix-gris">Nota interna del técnico (no sale en el PDF)</span><br />{{ r.nota }}</p>
                            <button type="button" class="min-h-11 self-start rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="usarNota(r.nota)">Usar en el texto del cliente</button>
                        </div>
                    </div>
                    <p v-if="ticket.revision.ok" class="text-sm text-green-700">{{ ticket.revision.ok }} {{ ticket.revision.ok === 1 ? 'componente quedo OK' : 'componentes quedaron OK' }}</p>
                    <p class="text-xs text-kredix-gris">Revisado por {{ ticket.revision.revisado_por ?? '-' }} el {{ ticket.revision.revisado_en }}</p>
                </div>

                <div v-if="ticket.diagnostico?.length" class="flex flex-col gap-2">
                    <p class="text-sm font-medium text-kredix-negro">Observaciones al recibir (formato anterior)</p>
                    <div v-for="d in ticket.diagnostico" :key="d.item" class="rounded-lg bg-gray-50 p-2 text-sm">
                        <span class="font-medium text-kredix-negro">{{ d.item }}:</span>
                        <span :class="d.estado === 'atencion' ? 'text-amber-700' : 'text-green-700'">{{ d.estado === 'atencion' ? 'Requiere atencion' : 'Bien' }}</span>
                        <p v-if="d.nota" class="mt-1 text-kredix-gris">{{ d.nota }}</p>
                    </div>
                </div>
            </template>

            <form v-else class="flex flex-col gap-3" @submit.prevent="guardarEdicion">
                <fieldset :disabled="editForm.trabajo_tienda" class="m-0 flex min-w-0 flex-col gap-1 border-0 p-0 disabled:opacity-50">
                    <label class="text-sm font-medium text-kredix-negro">Cliente</label>
                    <div v-if="clienteSeleccionado" class="flex items-center justify-between rounded-lg border border-gray-300 px-3 py-2">
                        <span class="text-sm text-kredix-negro">{{ clienteSeleccionado.nombre }}</span>
                        <button type="button" class="min-h-9 shrink-0 rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="quitarCliente">Cambiar</button>
                    </div>
                    <template v-else>
                        <input
                            v-model="busquedaCliente"
                            type="search"
                            placeholder="Buscar cliente por nombre, cedula o telefono..."
                            class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                            @input="onBusquedaClienteInput"
                        />
                        <div v-if="resultadosCliente.length > 0" class="flex flex-col gap-1 rounded-lg border border-gray-200 p-1">
                            <button
                                v-for="c in resultadosCliente"
                                :key="c.id"
                                type="button"
                                class="rounded-md px-2 py-1.5 text-left text-sm text-kredix-negro active:bg-gray-50"
                                @click="elegirCliente(c)"
                            >
                                {{ c.nombre }}
                            </button>
                        </div>

                        <button
                            v-if="!creandoCliente"
                            type="button"
                            class="flex min-h-9 self-start shrink-0 items-center gap-1.5 rounded-lg bg-kredix-negro px-3 text-sm font-medium text-white active:opacity-80"
                            @click="abrirCrearCliente"
                        >
                            <UserPlus :size="14" />
                            Crear cliente nuevo
                        </button>

                        <div v-if="creandoCliente" class="flex flex-col gap-2 rounded-lg border border-gray-200 bg-gray-50 p-3">
                            <p class="text-sm font-medium text-kredix-negro">Cliente nuevo (sin alta previa)</p>
                            <input
                                v-model="nuevoClienteNombre"
                                type="text"
                                placeholder="Nombre"
                                class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                            />
                            <PhoneInput v-model="nuevoClienteTelefono" />
                            <p v-if="nuevoClienteError" class="text-sm text-kredix-rojo">{{ nuevoClienteError }}</p>
                            <div class="flex gap-2">
                                <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarCrearCliente">
                                    Cancelar
                                </button>
                                <button
                                    type="button"
                                    class="min-h-11 flex-1 rounded-lg bg-kredix-negro text-sm font-semibold text-white disabled:opacity-60"
                                    :disabled="guardandoCliente || !nuevoClienteNombre.trim()"
                                    @click="guardarClienteNuevo"
                                >
                                    Crear y continuar
                                </button>
                            </div>
                        </div>
                    </template>
                    <p v-if="editForm.errors.cliente_id" class="text-sm text-kredix-rojo">{{ editForm.errors.cliente_id }}</p>
                </fieldset>
                <label class="flex min-h-11 items-center gap-2 rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro">
                    <input v-model="editForm.trabajo_tienda" type="checkbox" class="h-5 w-5" />
                    Trabajo de la tienda (sin cliente)
                </label>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">
                        {{ editForm.trabajo_tienda ? 'Trabajo a realizar' : 'Motivo de ingreso' }}
                        <span v-if="!editForm.trabajo_tienda" class="font-normal text-kredix-gris">(por que llego)</span>
                    </label>
                    <textarea v-model="editForm.motivo_ingreso" rows="2" class="rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                    <p v-if="editForm.errors.motivo_ingreso" class="text-sm text-kredix-rojo">{{ editForm.errors.motivo_ingreso }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Bicicleta (marca y modelo)</label>
                    <BiciAutocompletar v-model="editForm.bici_marca_modelo" :cliente-id="ticket.cliente?.id ?? null" @elegir="elegirBici" />
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Categoria</label>
                    <select v-model="editForm.categoria_bici" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option v-for="(etiqueta, valor) in etiquetas.categorias" :key="valor" :value="valor">{{ etiqueta }}</option>
                    </select>
                    <p v-if="editForm.errors.categoria_bici" class="text-sm text-kredix-rojo">{{ editForm.errors.categoria_bici }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Talla de rin <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <input v-model="editForm.talla_rin" type="text" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                </div>
                <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro">
                    <input v-model="editForm.es_electrica" type="checkbox" class="h-4 w-4" />
                    <Zap :size="16" class="text-amber-500" />
                    ¿Es electrica / asistida (e-bike)?
                </label>
                <div v-if="!editForm.trabajo_tienda" class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Tipo de servicio</label>
                    <select v-model="editForm.tipo_servicio" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option v-for="(etiqueta, valor) in etiquetas.paquetes" :key="valor" :value="valor">{{ etiqueta }}</option>
                    </select>
                </div>
                <div v-if="!editForm.trabajo_tienda" class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Monto</label>
                    <input v-model="editForm.monto_servicio" type="number" step="0.01" min="0" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <PresetsServicio :presets="presetsServicio" @elegir="sumarPreset" />
                </div>
                <div v-if="puedeIncluirArmado" class="flex flex-col gap-2">
                    <label class="flex min-h-14 items-start gap-3 rounded-lg border-4 border-kredix-negro p-3 text-base font-bold text-kredix-negro">
                        <input v-model="editForm.incluye_armado" type="checkbox" class="mt-0.5 h-6 w-6 shrink-0" />
                        <span>
                            Incluye armado
                            <span class="block text-sm font-normal text-kredix-gris">Marca ARMADO en la etiqueta, en la lista y en la bitácora.</span>
                        </span>
                    </label>
                    <div v-if="editForm.incluye_armado" class="flex flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Monto del armado <span class="font-normal text-kredix-gris">(opcional)</span></label>
                        <input v-model="editForm.monto_armado" type="number" step="0.01" min="0" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    </div>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Mecanico</label>
                    <select v-model="editForm.mecanico_id" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option v-for="m in mecanicos" :key="m.id" :value="m.id">{{ m.name }}</option>
                    </select>
                </div>

                <ComisionableCheck v-if="!editForm.trabajo_tienda" v-model="editForm.comisionable" />

                <FechaCompromiso v-model="editForm.fecha_compromiso" :config="compromisoConfig" :error="editForm.errors.fecha_compromiso" />

                <div class="flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="editando = false">Cancelar</button>
                    <button type="submit" class="min-h-11 flex-1 rounded-lg bg-kredix-negro text-sm font-semibold text-white disabled:opacity-60" :disabled="editForm.processing">Guardar</button>
                </div>
                <p v-if="exitoEdicion" class="text-sm font-medium text-green-700">{{ exitoEdicion }}</p>
            </form>
        </div>

        <div class="flex flex-col gap-3 rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
            <h2 class="font-medium text-kredix-negro">Repuestos</h2>

            <!-- solo ticket con cliente en proceso (el servidor manda la lista vacia en los demas casos); no bloquea nada -->
            <div v-if="ticket.repuestos_sin_precio?.length" class="flex flex-col gap-1 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="alert">
                <p class="font-semibold">Hay repuestos sin precio</p>
                <ul class="list-disc pl-5">
                    <li v-for="(nombre, i) in ticket.repuestos_sin_precio" :key="i">{{ nombre }}</li>
                </ul>
            </div>

            <p v-if="ticket.repuestos.length === 0" class="text-sm text-kredix-gris">Sin repuestos registrados.</p>
            <div v-for="r in ticket.repuestos" :key="r.id" class="flex items-center justify-between gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm">
                <span class="text-kredix-negro">{{ r.producto }} × {{ r.cantidad }}</span>
                <div class="flex items-center gap-2">
                    <span v-if="tieneCliente" class="text-kredix-gris">{{ formatMoney(r.precio) }}</span>
                    <button type="button" class="text-kredix-rojo" @click="eliminarRepuesto(r)">
                        <Trash2 :size="14" />
                    </button>
                </div>
            </div>
            <p v-if="tieneCliente && ticket.repuestos.length > 0" class="flex justify-between border-t border-gray-100 pt-2 text-sm font-semibold text-kredix-negro">
                <span>Total repuestos</span>
                <span class="tabular-nums">{{ formatMoney(totalRepuestos) }}</span>
            </p>
            <p v-if="exitoRepuesto" class="text-sm font-medium text-green-700">{{ exitoRepuesto }}</p>
            <p v-if="errorRepuesto" class="text-sm text-kredix-rojo">{{ errorRepuesto }}</p>

            <div v-if="tieneCliente" class="flex items-baseline justify-between rounded-lg bg-kredix-negro px-3 py-2.5">
                <span class="text-sm font-medium text-white">
                    Total del ticket
                    <span v-if="tieneMontoServicio || ticket.incluye_armado" class="block text-xs font-normal text-white/70">Repuestos + servicio<template v-if="ticket.incluye_armado"> + armado</template> ({{ formatMoney(totalRepuestos) }} + {{ formatMoney(ticket.monto_servicio || 0) }}<template v-if="ticket.incluye_armado"> + {{ formatMoney(ticket.monto_armado || 0) }}</template>)</span>
                </span>
                <span class="tabular-nums text-2xl font-bold text-white">{{ formatMoney(totalTicket) }}</span>
            </div>

            <form class="relative flex flex-col gap-3 border-t border-gray-100 pt-3 md:flex-row md:items-end md:gap-2" @submit.prevent="agregarRepuesto">
                <div class="flex flex-1 flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Producto</label>
                    <input v-model="repuestoForm.producto" type="text" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" @input="buscarSugerenciasRepuesto" />
                    <div v-if="sugerenciasRepuesto.length > 0" class="absolute top-full z-10 mt-1 w-full rounded-lg border border-gray-200 bg-white shadow-lg">
                        <button v-for="s in sugerenciasRepuesto" :key="s" type="button" class="block w-full px-3 py-2 text-left text-sm text-kredix-negro hover:bg-gray-50" @click="elegirSugerenciaRepuesto(s)">{{ s }}</button>
                    </div>
                </div>
                <div class="flex w-full flex-col gap-1 md:w-20">
                    <label class="text-sm font-medium text-kredix-negro">Cant.</label>
                    <input v-model="repuestoForm.cantidad" type="number" min="1" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                </div>
                <div v-if="tieneCliente" class="flex w-full flex-col gap-1 md:w-28">
                    <label class="text-sm font-medium text-kredix-negro">Precio</label>
                    <input v-model="repuestoForm.precio" type="number" step="0.01" min="0" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                </div>
                <button type="submit" class="flex min-h-11 items-center justify-center gap-1 rounded-lg bg-kredix-negro px-3 text-sm font-medium text-white disabled:opacity-60" :disabled="repuestoForm.processing">
                    <Plus :size="14" />
                    Agregar
                </button>
            </form>
        </div>

        <div class="flex flex-col gap-3 rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-medium text-kredix-negro">Texto para el cliente</h2>
                <span
                    v-if="textoCliente.estado"
                    class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
                    :class="{
                        'bg-green-100 text-green-800': textoCliente.estado === 'aprobado',
                        'bg-gray-100 text-kredix-negro': textoCliente.estado === 'borrador',
                        'bg-amber-100 text-amber-800': textoCliente.estado === 'desactualizado',
                    }"
                >
                    {{ { aprobado: 'Aprobado', borrador: 'Borrador', desactualizado: 'Desactualizado' }[textoCliente.estado] }}
                </span>
            </div>

            <p v-if="textoCliente.estado === 'borrador'" class="rounded-lg bg-gray-50 p-2 text-sm text-kredix-gris">
                Borrador {{ ORIGEN_LABEL[textoCliente.origen] ?? '' }}. No sale en el PDF hasta que alguien lo revise y lo guarde.
            </p>
            <p v-else-if="textoCliente.estado === 'desactualizado'" class="rounded-lg bg-amber-50 p-2 text-sm text-amber-800">
                La revisión cambió después de aprobar este texto. No sale en el PDF hasta que lo revises y lo guardes de nuevo.
            </p>
            <p v-if="textoCliente.ia?.estado === 'pendiente'" class="text-sm text-kredix-gris">La IA está redactando un texto…</p>
            <p v-if="textoCliente.ia?.estado === 'requiere_revision'" class="rounded-lg bg-amber-50 p-2 text-sm text-amber-800">
                La IA mencionó algo que no está en la revisión. Revísalo antes de usarlo.
            </p>
            <p v-if="errorTexto" class="text-sm text-kredix-rojo">{{ errorTexto }}</p>

            <template v-if="!mostrarEditor">
                <p class="whitespace-pre-line text-sm text-kredix-negro">{{ ticket.trabajo_realizado }}</p>
                <p class="text-xs text-kredix-gris">
                    <template v-if="textoCliente.aprobado_por">Aprobado por {{ textoCliente.aprobado_por }} el {{ textoCliente.aprobado_en }}</template>
                    <template v-else>Texto registrado antes de la aprobación de textos</template>
                </p>
                <button type="button" class="min-h-11 self-start rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="editandoTexto = true">Editar</button>
            </template>

            <form v-else class="flex flex-col gap-2" @submit.prevent="guardarTexto">
                <textarea
                    v-model="textoForm.trabajo_realizado"
                    rows="5"
                    placeholder="Qué le hicimos a la bici, en palabras para el cliente…"
                    class="rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                ></textarea>
                <p v-if="textoForm.errors.trabajo_realizado" class="text-sm text-kredix-rojo">{{ textoForm.errors.trabajo_realizado }}</p>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" class="min-h-11 rounded-lg bg-green-600 px-4 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50" :disabled="procesandoTexto || !textoForm.trabajo_realizado.trim()">
                        {{ procesandoTexto ? 'Guardando…' : (textoCliente.estado === 'aprobado' ? 'Guardar' : 'Guardar y aprobar') }}
                    </button>
                    <button v-if="editandoTexto" type="button" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="editandoTexto = false">Cancelar</button>
                    <button
                        type="button"
                        class="flex min-h-11 items-center gap-1.5 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro active:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                        :disabled="!textoForm.trabajo_realizado.trim()"
                        @click="vistaPrevia"
                    >
                        <Eye :size="16" aria-hidden="true" />
                        Vista previa
                    </button>
                </div>
            </form>

            <div v-if="ticket.revision || textoCliente.ia" class="flex flex-wrap gap-2 border-t border-gray-100 pt-3">
                <button
                    v-if="ticket.revision"
                    type="button"
                    class="min-h-11 rounded-lg border border-blue-600 px-3 text-sm font-medium text-blue-700 active:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="procesandoTexto"
                    @click="generarTexto('automatico')"
                >
                    Armar borrador desde la revisión
                </button>
                <button
                    v-if="textoCliente.ia?.texto"
                    type="button"
                    class="min-h-11 rounded-lg border border-blue-600 px-3 text-sm font-medium text-blue-700 active:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="procesandoTexto"
                    @click="generarTexto('ia')"
                >
                    Usar borrador de la IA
                </button>
                <button
                    v-else-if="textoCliente.ia && textoCliente.ia.estado !== 'pendiente'"
                    type="button"
                    class="min-h-11 rounded-lg border border-blue-600 px-3 text-sm font-medium text-blue-700 active:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="procesandoTexto"
                    @click="pedirTextoIa"
                >
                    Pedir borrador a la IA
                </button>
            </div>
            <p v-if="exitoTexto" class="text-sm font-medium text-green-700">{{ exitoTexto }}</p>

            <!-- todo lo demas que lleva el PDF, para que nada salga sin haberse visto -->
            <div v-if="ticket.revision" class="flex flex-col gap-2 rounded-lg bg-gray-50 p-3">
                <p class="text-sm font-medium text-kredix-negro">Lo que también verá el cliente</p>
                <!-- misma informacion que la tabla "Revision tecnica" del PDF, en lista para el celular -->
                <ul class="flex flex-col text-sm text-kredix-negro">
                    <li v-for="i in ticket.revision.intervenidos" :key="'pi' + i.componente" class="flex items-start justify-between gap-2 border-t border-gray-200 py-1.5">
                        <span><span class="font-medium">{{ i.componente }}</span> · {{ i.acciones.join(', ') }}</span>
                        <span class="shrink-0 rounded-full bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-800">Intervenido</span>
                    </li>
                    <li v-for="r in ticket.revision.recomendados" :key="'pr' + r.componente" class="flex items-start justify-between gap-2 border-t border-gray-200 py-1.5">
                        <span><span class="font-medium">{{ r.componente }}</span> · se recomienda cambio<span v-if="r.motivos.length"> ({{ r.motivos.join(', ') }})</span></span>
                        <span class="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">Recomendado</span>
                    </li>
                    <li v-if="ticket.revision.ok" class="border-t border-gray-200 py-1.5">
                        {{ ticket.revision.ok }} {{ ticket.revision.ok === 1 ? 'componente revisado' : 'componentes revisados' }} sin novedad
                    </li>
                </ul>
                <div v-if="ticket.revision.recomendados.length" class="flex flex-col gap-1 text-sm text-kredix-negro">
                    <p class="font-medium">Recomendaciones</p>
                    <p v-for="r in ticket.revision.recomendados" :key="'rr' + r.componente">
                        {{ r.componente }}<span v-if="r.motivos.length"> — {{ r.motivos.join(', ') }}</span>: se recomienda cambio en el próximo servicio.
                    </p>
                </div>
                <p class="text-xs text-kredix-gris">Revisado por: {{ ticket.revision.revisado_por ?? '-' }}<span v-if="ticket.revision.revisado_en"> el {{ ticket.revision.revisado_en }}</span></p>
            </div>
        </div>

        <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
            <div class="rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <FotosCasillas
                    titulo="Fotos de entrada"
                    :fotos="ticket.fotos_entrada"
                    :max="maxFotos"
                    :obligatoria="ticket.tipo_servicio !== 'vip'"
                    :procesando="fotosEstado.entrada.etapa"
                    :error="fotosEstado.entrada.error"
                    :exito="fotosEstado.entrada.exito"
                    @agregar="(archivo) => agregarFoto('entrada', archivo)"
                    @reemplazar="(foto, i, archivo) => reemplazarFoto('entrada', foto, i, archivo)"
                    @eliminar="(foto) => eliminarFoto('entrada', foto)"
                    @ver="(i) => abrirFoto(ticket.fotos_entrada, i)"
                />
            </div>
            <div class="rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <FotosCasillas
                    titulo="Fotos de salida"
                    :fotos="ticket.fotos_salida"
                    :max="maxFotos"
                    :obligatoria="ticket.tipo_servicio !== 'vip'"
                    :procesando="fotosEstado.salida.etapa"
                    :error="fotosEstado.salida.error"
                    :exito="fotosEstado.salida.exito"
                    @agregar="(archivo) => agregarFoto('salida', archivo)"
                    @reemplazar="(foto, i, archivo) => reemplazarFoto('salida', foto, i, archivo)"
                    @eliminar="(foto) => eliminarFoto('salida', foto)"
                    @ver="(i) => abrirFoto(ticket.fotos_salida, i)"
                />
            </div>
        </div>

        <div v-if="eliminandoTicket" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4" @click.self="cancelarEliminarTicket">
            <div class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">¿Eliminar el ticket #{{ ticket.id }}?</p>
                <p class="mt-1 text-sm text-kredix-gris">No se borra de la base de datos, solo deja de aparecer en el listado de Taller.</p>
                <div class="mt-3 flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Motivo <span class="font-normal text-kredix-gris">(obligatorio)</span></label>
                    <textarea
                        v-model="motivoEliminacionTicket"
                        rows="2"
                        placeholder="ej: ticket duplicado, creado por error"
                        class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                    ></textarea>
                </div>
                <div class="mt-4 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarEliminarTicket">
                        Cancelar
                    </button>
                    <button
                        type="button"
                        class="min-h-11 flex-1 rounded-lg bg-kredix-rojo text-sm font-semibold text-white disabled:opacity-60"
                        :disabled="!motivoEliminacionTicket.trim() || eliminandoTicketProcesando"
                        @click="doEliminarTicket"
                    >
                        Si, eliminar
                    </button>
                </div>
            </div>
        </div>

        <ComprobanteLightbox :fotos="fotoModalUrls" :indice-inicial="fotoModalIndice" @close="fotoModalUrls = []" />

        <!-- ticket fisico 58mm: oculto en pantalla, el <style> de abajo lo
        hace visible (y oculta todo lo demas) solo durante @media print --
        se perfora y ata a la bici con cuerda/clip, nunca adhesivo -->
        <div class="ticket-print hidden text-center">
            <p class="text-xs font-semibold">{{ empresaNombre }}</p>
            <p class="text-[10px]">TICKET DE TALLER</p>

            <!-- jerarquia: nombre del cliente es el elemento MAS GRANDE (asi
            se refieren a las bicis en el taller real, no por numero). Sin
            cliente (armado interno anonimo) el numero de ticket toma ese lugar --
            nunca queda sin protagonista visual -->
            <p v-if="ticket.cliente" class="my-1 text-3xl font-bold leading-tight">{{ ticket.cliente.nombre }}</p>
            <p class="font-bold" :class="ticket.cliente ? 'text-lg' : 'my-1 text-4xl'">#{{ ticket.id }}</p>

            <p v-if="ticket.incluye_armado" class="marca-armado my-1 inline-block bg-black px-2 text-lg font-bold text-white">+ ARMADO</p>
            <!-- total del ticket; el trabajo de la tienda no lleva cifra -->
            <template v-if="ticket.total !== null">
                <p class="text-2xl font-bold leading-tight">{{ formatMoney(ticket.total) }}</p>
                <p class="text-[10px] font-semibold uppercase tracking-wide">{{ ETIQUETA_TOTAL[ticket.etiqueta_total] }}</p>
            </template>

            <p class="text-xs">{{ formatFecha(ticket.created_at) }}</p>
            <p v-if="ticket.fecha_compromiso" class="text-sm font-bold">Entrega: {{ formatFecha(ticket.fecha_compromiso).slice(0, 5) }}</p>
            <p class="text-sm">{{ ticket.bici_marca_modelo }}</p>
            <p v-if="ticket.mecanico" class="text-xs">Mecanico: {{ ticket.mecanico.name }}</p>
            <p v-if="ticket.motivo_ingreso" class="truncate text-xs" :title="ticket.motivo_ingreso">{{ tieneCliente ? 'Motivo' : 'Trabajo' }}: {{ ticket.motivo_ingreso }}</p>
            <p v-if="ticket.tipo_servicio" class="text-xs">{{ TIPO_SERVICIO_LABEL[ticket.tipo_servicio] ?? ticket.tipo_servicio }}</p>

            <img :src="ticketQrDataUri" alt="QR del ticket" class="mx-auto mt-2 h-[2.8cm] w-[2.8cm]" />
        </div>
    </div>
</template>

<style>
/* Xprinter XP-58IIHT (termica 58mm, USB) -- impresora estandar del SO, sin
ESC/POS de bajo nivel. Aisla el ticket con visibility (no display) para que
la impresora no reserve espacio para el resto de la pagina oculta. Margen
superior de la propia .ticket-print (no @page) para dejar 1cm en blanco y
poder perforar sin tapar texto, aun con @page margin en 0 */
@media print {
    @page {
        size: 58mm auto;
        margin: 0;
    }
    body * {
        visibility: hidden;
    }
    .ticket-print,
    .ticket-print * {
        visibility: visible;
    }
    /* la marca ARMADO se lee aunque la impresora no pinte fondos: borde negro y
    texto negro en negrita, sin depender de print-color-adjust */
    .marca-armado {
        background: transparent !important;
        color: #000 !important;
        border: 2px solid #000;
        font-weight: 700;
    }
    .ticket-print {
        display: block !important;
        position: absolute;
        top: 0;
        left: 0;
        width: 58mm;
        padding: 1.2cm 3mm 4mm;
    }
}
</style>
