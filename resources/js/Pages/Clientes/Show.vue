<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import axios from 'axios';
import { ArrowDown, ArrowUp, ChevronDown, Download, FileText, ImageOff, Link2, MessageCircle, NotebookPen, Pencil, Plus, Printer, Repeat, Search, Trash2, X } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import BackButton from '../../Components/BackButton.vue';
import ComprobanteLightbox from '../../Components/ComprobanteLightbox.vue';
import FotoInput from '../../Components/FotoInput.vue';
import ExpedienteDocumentos from '../../Components/ExpedienteDocumentos.vue';
import LectorSerialesFoto from '../../Components/LectorSerialesFoto.vue';
import { abrirPdf as abrirPdfGuardado } from '../../lib/abrirPdf';
import SerialesAgregar from '../../Components/SerialesAgregar.vue';
import WhatsappCobranza from '../../Components/WhatsappCobranza.vue';
import EtiquetaImpresion from '../../Components/EtiquetaImpresion.vue';
import { imprimirEtiqueta } from '../../lib/imprimirEtiqueta';
import EstadoValidacionLed from '../../Components/EstadoValidacionLed.vue';
import PhoneInput from '../../Components/PhoneInput.vue';
import TasaBcvInput from '../../Components/TasaBcvInput.vue';
import UserAvatar from '../../Components/UserAvatar.vue';
import { colorDias } from '../../lib/colorDias';
import { convertirHeicSiEsNecesario, MENSAJE_HEIC_FALLO } from '../../lib/convertirHeic';
import { comprimirImagenSiEsNecesario } from '../../lib/forzarVertical';
import { estadoValidacionEfectivo } from '../../lib/estadoValidacion';
import { formatFecha } from '../../lib/formatFecha';
import { formatMoney } from '../../lib/formatMoney';
import { formatPhoneDisplay } from '../../lib/formatPhone';
import { etiquetaMetodoPago } from '../../lib/metodoPago';

// "1 mes, mensual" / "2 meses, mensual"
const textoPlazo = (plazo, frecuencia) => `${plazo} ${Number(plazo) === 1 ? 'mes' : 'meses'}, ${frecuencia}`;

defineOptions({ layout: AppLayout });

const props = defineProps({
    cliente: { type: Object, required: true },
    siguienteClienteId: { type: Number, default: null },
    movimientos: { type: Array, required: true },
    saldoPendiente: { type: [Number, String], required: true },
    totalCobrado: { type: [Number, String], required: true },
    totalOtorgado: { type: [Number, String], required: true },
    ultimoAbonoFecha: { type: String, default: null },
    diasSinAbonar: { type: Number, default: null },
    reglas: { type: Array, required: true },
    compromisosCuotas: { type: Array, default: () => [] },
    planesFinanciamiento: { type: Array, default: () => [] },
    // selector de mensajes de cobranza: { tiene_telefono, preseleccion, tipos: [{ tipo, etiqueta, habilitado, pista, texto }] }
    whatsappCobranza: { type: Object, required: true },
    tasaBcvCargo: { type: Object, default: null },
    usuarios: { type: Array, default: () => [] },
    // puente ActivoPOS activo (hay fecha de arranque en Configuracion): avisa que una venta aqui no descuenta stock alla
    puenteActivoPos: { type: Boolean, default: false },
    // expediente: documentos subidos + comprobantes de abonos; tipos = {clave: etiqueta}
    documentos: { type: Array, default: () => [] },
    tiposDocumento: { type: Object, default: () => ({}) },
    // lectura IA disponible (interruptor + key): sin ella no aparecen los botones de leer seriales
    lectorIa: { type: Boolean, default: false },
});

// equivalente JS de Str::slug() de Laravel -- solo para que la URL sea legible,
// el backend nunca confia en esto para resolver el cliente (ver comentario en
// routes/web.php). Regex de marcas diacriticas armado via fromCharCode: equivale
// a /[̀-ͯ]/g, escrito asi para que el rango unicode nunca se corrompa
// en herramientas de edicion que normalizan texto.
const REGEX_DIACRITICOS = new RegExp(String.fromCharCode(91, 92, 117, 48, 51, 48, 48, 45, 92, 117, 48, 51, 54, 102, 93), 'g');

function slug(texto) {
    return texto
        .normalize('NFD')
        .replace(REGEX_DIACRITICOS, '')
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

// el nombre del cliente va en la URL (no solo en Content-Disposition) porque
// iOS/WebKit ignora el filename= del header al guardar/compartir desde el visor
// nativo y usa el ultimo segmento de la URL en su lugar -- el {id} en la ruta
// sigue siendo lo unico que el backend usa para resolver el cliente.

// PWA instalada en iOS (icono en pantalla de inicio) renderiza el PDF inline
// en WKWebView sin ningun toolbar -- ni boton de compartir, ni forma de salir.
// window.open() NO escapa ese contenedor (confirmado con el operador). Unico
// mecanismo que si invoca el share sheet nativo del sistema desde adentro de
// una PWA standalone es Web Share API con el PDF como File. Se restringe a
// iOS via userAgent porque Android/desktop ya funcionan bien con window.open()
// y no deben cambiar de comportamiento.
const esIOS = /iPhone|iPad|iPod/.test(navigator.userAgent);

async function abrirPdf() {
    const nombreSlug = slug(props.cliente.nombre) || 'cliente';
    const url = `/clientes/${props.cliente.id}/estado-cuenta-${nombreSlug}.pdf`;

    if (esIOS && navigator.canShare) {
        try {
            const blob = await (await fetch(url)).blob();
            const file = new File([blob], `estado-cuenta-${nombreSlug}.pdf`, { type: 'application/pdf' });
            if (navigator.canShare({ files: [file] })) {
                await navigator.share({ files: [file] });
                return;
            }
        } catch (error) {
            if (error.name === 'AbortError') return; // usuario cerro el share sheet, no abrir fallback
        }
    }

    window.open(url, '_blank', 'noopener');
}

// mismo generador de PDF, ?descargar=1 le indica al controller usar download()
// (Content-Disposition: attachment) en vez de stream() -- para que el archivo
// quede en el dispositivo (Descargas) y el usuario lo adjunte manualmente donde
// quiera, sin depender del boton de compartir del visor nativo
function descargarPdf() {
    const nombreSlug = slug(props.cliente.nombre) || 'cliente';
    window.open(`/clientes/${props.cliente.id}/estado-cuenta-${nombreSlug}.pdf?descargar=1`, '_blank', 'noopener');
}

function cambiarResponsable(event) {
    router.patch(
        `/clientes/${props.cliente.id}/responsable`,
        { usuario_responsable_id: event.target.value || null },
        { preserveScroll: true }
    );
}

const editandoCliente = ref(false);

const editClienteForm = useForm({
    nombre: props.cliente.nombre,
    telefono: props.cliente.telefono,
    email: props.cliente.email ?? '',
    cedula: props.cliente.cedula ?? '',
    direccion: props.cliente.direccion ?? '',
    notas: props.cliente.notas ?? '',
    contacto_alterno_nombre: props.cliente.contacto_alterno_nombre ?? '',
    contacto_alterno_telefono: props.cliente.contacto_alterno_telefono ?? '',
});

function abrirEditarCliente() {
    editClienteForm.clearErrors();
    editClienteForm.nombre = props.cliente.nombre;
    editClienteForm.telefono = props.cliente.telefono;
    editClienteForm.email = props.cliente.email ?? '';
    editClienteForm.cedula = props.cliente.cedula ?? '';
    editClienteForm.direccion = props.cliente.direccion ?? '';
    editClienteForm.notas = props.cliente.notas ?? '';
    editClienteForm.contacto_alterno_nombre = props.cliente.contacto_alterno_nombre ?? '';
    editClienteForm.contacto_alterno_telefono = props.cliente.contacto_alterno_telefono ?? '';
    editandoCliente.value = true;
}

function cancelarEditarCliente() {
    editClienteForm.clearErrors();
    editandoCliente.value = false;
}

function submitEditarCliente() {
    editClienteForm.put(`/clientes/${props.cliente.id}`, {
        preserveScroll: true,
        onSuccess: () => {
            editandoCliente.value = false;
        },
    });
}

// misma regla que App\Support\ReferenciaPago (el backend es quien la exige): solo una pista para el operador
function placeholderReferencia(metodo) {
    if (metodo === 'pago_movil' || metodo === 'transferencia') return 'Al menos 4 dígitos del comprobante (ej. 0123)';
    if (metodo === 'zelle' || metodo === 'binance') return 'Número de confirmación u orden, no un nombre';
    return '';
}

const buscandoEnEventos = ref(false);
const eventosAbierto = ref(false);
const prospectoEncontrado = ref(null);
const eventosSinMatch = ref(false);
const seleccionFusion = ref({ nombre: false, ci: false, telefono: false, correo: false });

async function buscarEnEventos() {
    buscandoEnEventos.value = true;
    try {
        const response = await fetch(`/clientes/${props.cliente.id}/buscar-en-eventos`, {
            headers: { Accept: 'application/json' },
        });
        const data = await response.json();
        prospectoEncontrado.value = data.prospecto;
        eventosSinMatch.value = !data.prospecto;
        // preseleccionado: usar valor de Eventos solo cuando el campo actual del
        // cliente esta vacio -- si ya tiene dato, "mantener actual" por defecto.
        // Un match "posible" (sin cedula que lo confirme) no preselecciona nada:
        // primero se verifica que sea la misma persona
        const seguro = data.prospecto?.nivel === 'seguro';
        seleccionFusion.value = {
            nombre: false,
            ci: seguro && !props.cliente.cedula && !!data.prospecto?.ci,
            telefono: seguro && !props.cliente.telefono && !!data.prospecto?.telefono,
            correo: seguro && !props.cliente.email && !!data.prospecto?.correo,
        };
        eventosAbierto.value = true;
    } finally {
        buscandoEnEventos.value = false;
    }
}

function cerrarEventosModal() {
    eventosAbierto.value = false;
    prospectoEncontrado.value = null;
    eventosSinMatch.value = false;
}

function confirmarFusion() {
    const campos = Object.entries(seleccionFusion.value).filter(([, usar]) => usar).map(([campo]) => campo);

    router.post(`/clientes/${props.cliente.id}/fusionar-prospecto`, {
        prospecto_id: prospectoEncontrado.value.id,
        campos,
    }, {
        preserveScroll: true,
        onSuccess: cerrarEventosModal,
    });
}

function descartarMatch() {
    router.post(`/clientes/${props.cliente.id}/descartar-prospecto`, {
        prospecto_id: prospectoEncontrado.value.id,
    }, {
        preserveScroll: true,
        onSuccess: cerrarEventosModal,
    });
}

const eliminandoCliente = ref(false);
const eliminarPaso = ref(1);

function confirmarEliminarCliente() {
    eliminandoCliente.value = true;
    eliminarPaso.value = 1;
}

function avanzarEliminarCliente() {
    eliminarPaso.value = 2;
}

function cancelarEliminarCliente() {
    eliminandoCliente.value = false;
    eliminarPaso.value = 1;
}

function doEliminarCliente() {
    router.delete(`/clientes/${props.cliente.id}`, { preserveScroll: true });
}

const porcentajeCobrado = computed(() => {
    const otorgado = Number(props.totalOtorgado);
    if (otorgado <= 0) {
        return 0;
    }
    return Math.round((Number(props.totalCobrado) / otorgado) * 100);
});

const anchoBarraCobrado = computed(() => Math.min(100, Math.max(0, porcentajeCobrado.value)));

// movimientos ya viene sin eliminados (soft-delete excluido por defecto en la query) --
// "activo" aqui simplemente significa que sigue en este arreglo
const tieneCargoBcvActivo = computed(() => Number(props.saldoPendiente) > 0
    && props.movimientos.some((m) => m.tipo === 'cargo' && m.modalidad_precio === 'bcv'));

// contacto alterno: abre el mensaje preseleccionado (recordatorio o estado de cuenta)
const waLinkAlterno = computed(() => {
    if (!props.cliente.contacto_alterno_telefono) {
        return null;
    }
    const sugerido = props.whatsappCobranza.tipos.find((t) => t.tipo === props.whatsappCobranza.preseleccion)?.texto ?? '';
    return `https://wa.me/${props.cliente.contacto_alterno_telefono.replace(/\D/g, '')}?text=${encodeURIComponent(sugerido)}`;
});

// "Imprimir datos de envio": las cuatro lineas del cliente (Nombre, Cedula, Telefono, Direccion) por el mismo
// mecanismo de las etiquetas; la linea sin dato se omite. Nada se guarda: solo queda el evento sin contenido.
const bloquesEnvio = computed(() => [
    ['Nombre', props.cliente.nombre],
    ['Cédula', props.cliente.cedula],
    ['Teléfono', formatPhoneDisplay(props.cliente.telefono)],
    ['Dirección', props.cliente.direccion],
].filter(([, valor]) => !!valor?.toString().trim()).map(([titulo, valor]) => ({ tipo: 'campo', titulo, texto: valor.toString().trim() })));

function imprimirDatosEnvio() {
    if (bloquesEnvio.value.length === 0) return;
    axios.post('/etiquetas/impresa', { modo: 'ficha_cliente' }).catch(() => {});
    imprimirEtiqueta();
}

const mensajePdfForm = useForm({
    mensaje_pdf: props.cliente.mensaje_pdf ?? '',
});

function guardarMensajePdf() {
    mensajePdfForm.transform((data) => ({ ...data, _method: 'patch' })).post(`/clientes/${props.cliente.id}/mensaje-pdf`, {
        preserveScroll: true,
    });
}

function borrarMensajePdf() {
    mensajePdfForm.mensaje_pdf = '';
    guardarMensajePdf();
}

const mostrarMensajePdf = ref(false);

// rojo = urgencia/mora/deuda, verde = pago/bien -- nunca al reves
const ESTILO_MOVIMIENTO = {
    cargo: { signo: '+', color: 'text-orange-600', icono: ArrowUp },
    abono: { signo: '-', color: 'text-green-600', icono: ArrowDown },
    ajuste_devolucion: { signo: '-', color: 'text-green-600', icono: Repeat },
};

function estiloMovimiento(tipo) {
    return ESTILO_MOVIMIENTO[tipo] ?? { signo: '', color: 'text-kredix-negro', icono: null };
}

// marcador propio del importador de registros en papel -- ruido de auditoria,
// no un comentario real de operador; se oculta de la vista normal pero sigue
// visible dentro del modal de Editar para quien necesite auditar el origen
const MARCADOR_COMENTARIO_IMPORTADO = 'Importado de registro en papel';

function esComentarioVisible(comentario) {
    return !!comentario && !comentario.startsWith(MARCADOR_COMENTARIO_IMPORTADO);
}

const BADGE_TIPO = {
    cargo: 'bg-orange-100 text-orange-700',
    abono: 'bg-green-100 text-green-700',
    ajuste_devolucion: 'bg-green-100 text-green-700',
    gestion: 'bg-gray-100 text-kredix-gris',
};

function badgeTipo(tipo) {
    return BADGE_TIPO[tipo] ?? 'bg-gray-100 text-kredix-gris';
}

// capa de traduccion visual -- el valor real en BD y en toda comparacion logica
// (tipo === 'cargo', WHERE tipo = 'cargo', filtros de Cartera/Cartelera) sigue
// siendo 'cargo', esto solo cambia lo que el usuario lee en pantalla
function etiquetaTipo(tipo) {
    return tipo === 'cargo' ? 'Compra' : tipo;
}

// toISOString() extrae la fecha en UTC -- entre las 8pm y medianoche hora Venezuela
// (UTC-4) eso adelanta la fecha al dia siguiente. Se arman los componentes locales
// a mano para que "hoy" respete el reloj del dispositivo, no UTC.
function today() {
    const d = new Date();
    const mes = String(d.getMonth() + 1).padStart(2, '0');
    const dia = String(d.getDate()).padStart(2, '0');
    return `${d.getFullYear()}-${mes}-${dia}`;
}

const movimientosConSaldo = computed(() => {
    let saldo = 0;
    return props.movimientos.map((m) => {
        if (m.tipo === 'gestion') {
            return { ...m, saldoAcumulado: saldo };
        }
        const monto = parseFloat(m.monto) || 0;
        saldo += m.tipo === 'cargo' ? monto : -monto;
        return { ...m, saldoAcumulado: saldo };
    });
});

const busquedaMovimientos = ref('');

const movimientosFiltrados = computed(() => {
    const q = busquedaMovimientos.value.trim().toLowerCase();
    if (!q) return movimientosConSaldo.value;
    return movimientosConSaldo.value.filter((m) => {
        const descripcion = (m.descripcion ?? '').toLowerCase();
        const comentario = (m.comentario ?? '').toLowerCase();
        const fecha = (m.fecha ?? '').toLowerCase();
        return descripcion.includes(q) || comentario.includes(q) || fecha.includes(q);
    });
});

// formMode: null | 'cargo' | 'abono' | 'editar'
const formMode = ref(null);
const fabAbierto = ref(false);
const plazoSugerido = ref(null);

function productoVacio() {
    return { descripcion: '', cantidad: '', precio_unitario: '', pendiente_entrega: false, lleva_serial: false, seriales: [] };
}

const cargoForm = useForm({
    cliente_id: props.cliente.id,
    tipo: 'cargo',
    fecha: today(),
    productos: [productoVacio()],
    modalidad_precio: 'divisa',
    plazo_meses: '',
    frecuencia_pago: 'mensual',
    moneda: 'usd',
    tasa_cambio: '',
    foto_producto: null,
    // foto/PDF de donde se leyeron los seriales: queda en el expediente (tipo «Lista de seriales»)
    archivo_seriales: null,
    es_contado: false,
    es_financiada: false,
    monto_inicial: '',
    metodo_pago_inicial: 'efectivo',
    numero_cuotas_financiamiento: 3,
    porcentaje_mora: 10,
});

function agregarProducto() {
    cargoForm.productos.push(productoVacio());
}

function quitarProducto(i) {
    cargoForm.productos.splice(i, 1);
}

const sugerenciasProducto = ref([]);
const sugerenciaProductoIndex = ref(null);
let sugerenciasProductoTimeout = null;

// texto libre siempre se acepta -- esto solo sugiere, nunca bloquea ni exige
// elegir una opcion existente para poder guardar
function buscarSugerenciasProducto(i) {
    sugerenciaProductoIndex.value = i;
    clearTimeout(sugerenciasProductoTimeout);

    const texto = cargoForm.productos[i].descripcion.trim();
    if (texto.length < 2) {
        sugerenciasProducto.value = [];
        return;
    }

    sugerenciasProductoTimeout = setTimeout(async () => {
        try {
            // detalle=1: cada sugerencia trae {nombre, lleva_serial} para preseleccionar la casilla
            const res = await fetch(`/productos?q=${encodeURIComponent(texto)}&detalle=1`);
            sugerenciasProducto.value = res.ok ? await res.json() : [];
        } catch {
            sugerenciasProducto.value = [];
        }
    }, 250);
}

// un campo de serial por unidad cuando la linea "lleva serial": el arreglo sigue a la cantidad y a la casilla
watch(() => cargoForm.productos.map((p) => [p.lleva_serial, p.cantidad]), () => {
    cargoForm.productos.forEach((p) => {
        const n = p.lleva_serial ? Math.min(Math.max(Math.floor(parseFloat(p.cantidad) || 0), 0), 50) : 0;
        while (p.seriales.length < n) p.seriales.push('');
        if (p.seriales.length > n) p.seriales.splice(n);
    });
}, { deep: true });

// corregir un serial ya registrado (typo): edicion en linea, con huella en el servidor
const serialEditando = ref(null);
const errorSerial = ref('');

function editarSerial(s) {
    errorSerial.value = '';
    serialEditando.value = { id: s.id, valor: s.serial };
}

function guardarSerial() {
    router.put(`/seriales/${serialEditando.value.id}`, { serial: serialEditando.value.valor }, {
        preserveScroll: true,
        onSuccess: () => { serialEditando.value = null; },
        onError: (errores) => { errorSerial.value = errores.serial ?? 'No se pudo guardar el serial.'; },
    });
}

function elegirSugerenciaProducto(i, sugerencia) {
    cargoForm.productos[i].descripcion = sugerencia.nombre;
    // el catalogo recuerda si este articulo lleva serial: sale marcado, se puede desmarcar
    cargoForm.productos[i].lleva_serial = !!sugerencia.lleva_serial;
    sugerenciasProducto.value = [];
    sugerenciaProductoIndex.value = null;
}

watch(() => cargoForm.modalidad_precio, (val) => {
    if (val === 'divisa') {
        cargoForm.tasa_cambio = '';
    } else if (val === 'bcv') {
        // sin input visible en el formulario -- se autocompleta con la tasa BCV
        // del dia igual que hacia TasaBcvInput, editable solo desde Editar
        cargoForm.tasa_cambio = props.tasaBcvCargo?.rate ?? '';
    }
});

const faltaTasaBcv = computed(() => cargoForm.modalidad_precio === 'bcv' && !cargoForm.tasa_cambio);
const faltaTasaBcvEdit = computed(() => editForm.modalidad_precio === 'bcv' && !editForm.tasa_cambio);

const montoCargo = computed(() => cargoForm.productos.reduce((suma, p) => suma + (parseFloat(p.cantidad) || 0) * (parseFloat(p.precio_unitario) || 0), 0));

function actualizarSugerencia() {
    const regla = props.reglas.find((r) => montoCargo.value >= parseFloat(r.monto_min) && montoCargo.value <= parseFloat(r.monto_max));
    const sugerido = regla ? regla.plazo_min_meses : null;

    if (cargoForm.plazo_meses === '' || Number(cargoForm.plazo_meses) === plazoSugerido.value) {
        cargoForm.plazo_meses = sugerido ?? '';
    }
    plazoSugerido.value = sugerido;
}

const fotoProductoHeicError = ref('');

async function onFotoProductoChange(archivos) {
    fotoProductoHeicError.value = '';
    const convertido = await convertirHeicSiEsNecesario(archivos[0] ?? null);
    if (convertido === null) {
        fotoProductoHeicError.value = MENSAJE_HEIC_FALLO;
        return;
    }
    cargoForm.foto_producto = await comprimirImagenSiEsNecesario(convertido);
}

// preview en vivo, puramente informativo -- el backend recalcula esto de forma
// autoritativa al guardar, el monto por cuota mostrado aqui nunca se envia
const montoAFinanciar = computed(() => Math.max(0, montoCargo.value - (parseFloat(cargoForm.monto_inicial) || 0)));
const montoPorCuotaAprox = computed(() => {
    const n = Math.max(1, parseInt(cargoForm.numero_cuotas_financiamiento) || 1);
    return montoAFinanciar.value / n;
});

// seriales leidos de una foto/PDF: uno por unidad, en el orden de las lineas que llevan serial, solo en campos vacios
const serialesSobrantes = ref([]);
function repartirSerialesLeidos({ seriales, archivo }) {
    const yaPuestos = new Set(cargoForm.productos.flatMap((p) => p.seriales).map((v) => String(v).trim().toUpperCase()).filter(Boolean));
    const cola = seriales.filter((s) => !yaPuestos.has(s));
    for (const p of cargoForm.productos) {
        if (!p.lleva_serial) continue;
        p.seriales = p.seriales.map((v) => (String(v).trim() === '' && cola.length ? cola.shift() : v));
    }
    serialesSobrantes.value = cola;
    cargoForm.archivo_seriales = archivo;
}

// cargos del cliente para ligar un documento del expediente a una compra
const comprasDelCliente = computed(() => props.movimientos.filter((m) => m.tipo === 'cargo').map((m) => ({ id: m.id, descripcion: m.descripcion, fecha: m.fecha })).reverse());

function submitCargo() {
    cargoForm.post('/movimientos', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            cargoForm.reset();
            cargoForm.tipo = 'cargo';
            cargoForm.fecha = today();
            cargoForm.productos = [productoVacio()];
            cargoForm.moneda = 'usd';
            cargoForm.frecuencia_pago = 'mensual';
            cargoForm.modalidad_precio = 'divisa';
            cargoForm.es_contado = false;
            cargoForm.es_financiada = false;
            cargoForm.monto_inicial = '';
            cargoForm.metodo_pago_inicial = 'efectivo';
            cargoForm.numero_cuotas_financiamiento = 3;
            cargoForm.porcentaje_mora = 10;
            plazoSugerido.value = null;
            serialesSobrantes.value = [];
            formMode.value = null;
        },
    });
}

const esAjuste = ref(false);

const abonoForm = useForm({
    cliente_id: props.cliente.id,
    tipo: 'abono',
    fecha: today(),
    descripcion: '',
    monto: '',
    moneda: 'usd',
    // sin input visible en el formulario -- se autocompleta con la tasa BCV del
    // dia (mismo valor que TasaBcvInput usaba automaticamente), editable solo
    // desde el modal de Editar si hace falta corregirla despues
    tasa_cambio: props.tasaBcvCargo?.rate ?? '',
    metodo_pago: 'efectivo',
    referencia: '',
    comentario: '',
    comprobante: null,
    plan_financiamiento_id: '',
    // JSON de lo que leyo la IA del comprobante (trazabilidad en movimientos_cuenta.lectura_ia); '' = sin lectura
    lectura_ia: '',
});

// solo planes con al menos una cuota no cubierta pueden recibir un abono
// nuevo -- un plan totalmente pagado no tiene sentido ofrecerlo aqui
const planesConCuotasPendientes = computed(() =>
    props.planesFinanciamiento.filter((p) => p.cuotas.some((c) => c.estado !== 'cubierta'))
);

// mientras haya un plan con saldo pendiente, el abono NO puede "salir por el
// costado" del plan (bug real: saldo general y cuotas se desincronizan) -- se
// preselecciona obligatoriamente, sin opcion de dejarlo vacio
watch(
    planesConCuotasPendientes,
    (planes) => {
        if (planes.length > 0 && !planes.some((p) => p.id === abonoForm.plan_financiamiento_id)) {
            abonoForm.plan_financiamiento_id = planes[0].id;
        }
    },
    { immediate: true }
);

const comprobanteHeicError = ref('');

async function onFileChange(archivos) {
    comprobanteHeicError.value = '';
    const convertido = await convertirHeicSiEsNecesario(archivos[0] ?? null);
    if (convertido === null) {
        comprobanteHeicError.value = MENSAJE_HEIC_FALLO;
        return;
    }
    abonoForm.comprobante = await comprimirImagenSiEsNecesario(convertido);
    leerComprobante(abonoForm.comprobante);
}

// Lectura IA del comprobante (POST /movimientos/leer-comprobante): AUTOCOMPLETA, nunca envia ni valida el pago.
// Regla de moneda (Carlos, 2026-12-19): USD/USDT llena el monto; Bs NO se convierte -- se muestra lo leido arriba
// del monto y la persona escribe el equivalente en $. Con la IA apagada o caida el modal sigue manual, sin aviso de error.
const leyendoComprobante = ref(false);
const lecturaIa = ref(null);
const avisoLectura = ref('');
// campo del formulario -> valor que puso la IA (muestra «leído» mientras la persona no lo cambie)
const camposLeidos = ref({});
let secuenciaLectura = 0;
const VALORES_INICIALES_ABONO = { metodo_pago: 'efectivo', referencia: '', monto: '', comentario: '' };

function formatBs(monto) {
    return 'Bs ' + Number(monto).toLocaleString('es-VE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function esLeido(campo) {
    return campo in camposLeidos.value && String(abonoForm[campo] ?? '') === String(camposLeidos.value[campo]);
}

// solo se pisa un campo vacio/por defecto o uno que puso la IA en una lectura anterior -- nunca lo que escribio la persona
function puedePisar(campo) {
    const actual = String(abonoForm[campo] ?? '');
    return actual === String(campo === 'fecha' ? today() : VALORES_INICIALES_ABONO[campo]) || esLeido(campo);
}

const montoBsLeido = computed(() => (lecturaIa.value && lecturaIa.value.monto_usd == null && lecturaIa.value.monto ? lecturaIa.value : null));
const revisarMonto = computed(() => lecturaIa.value !== null && (abonoForm.monto === '' || abonoForm.monto === null));
const revisarReferencia = computed(() => lecturaIa.value !== null && abonoForm.metodo_pago !== 'efectivo' && String(abonoForm.referencia ?? '').trim().length < 4);

// «Pendiente de validación · Zelle (Bank of America) · ref. x7v32pv9n · a DAVID CHEEIN · cta. …0425 · 19/12/2026 · «Pago»»
// (adenda v2: todo lo leido, no solo lo que llena campos; la cuenta solo con sus ultimos 4)
function comentarioLeido(l) {
    const metodo = l.metodo ? etiquetaMetodoPago(l.metodo) : '';
    const via = metodo && l.plataforma ? `${metodo} (${l.plataforma})` : (metodo || l.plataforma || 'leído del comprobante');
    const partes = [
        via,
        l.referencia ? `ref. ${l.referencia}` : 'sin referencia',
        l.monto_bs ? formatBs(l.monto_bs) : null,
        l.remitente ? `de ${l.remitente}` : null,
        l.destinatario ? `a ${l.destinatario}` : null,
        l.cuenta_origen ? `cta. …${l.cuenta_origen}` : null,
        l.fecha ? formatFecha(l.fecha) + (l.hora ? ` ${l.hora}` : '') : null,
        l.mensaje ? `«${l.mensaje}»` : null,
    ].filter(Boolean);
    return `Pendiente de validación · ${partes.join(' · ')}`.slice(0, 1000);
}

function cancelarLectura() {
    secuenciaLectura++;
    leyendoComprobante.value = false;
}

function limpiarLectura() {
    cancelarLectura();
    lecturaIa.value = null;
    avisoLectura.value = '';
    camposLeidos.value = {};
    abonoForm.lectura_ia = '';
}

async function leerComprobante(archivo) {
    if (!archivo || esAjuste.value) return;
    const secuencia = ++secuenciaLectura;
    leyendoComprobante.value = true;
    avisoLectura.value = '';
    try {
        const datos = new FormData();
        datos.append('comprobante', archivo);
        const { data } = await axios.post('/movimientos/leer-comprobante', datos);
        if (secuencia !== secuenciaLectura) return;
        if (data.disponible) {
            aplicarLectura({ ...data.lectura, modelo: data.modelo });
        }
    } catch {
        // fail-open: sin lectura, el operador completa a mano como siempre
    } finally {
        if (secuencia === secuenciaLectura) leyendoComprobante.value = false;
    }
}

function aplicarLectura(l) {
    const puestos = {};
    const poner = (campo, valor) => {
        if (valor === null || valor === undefined || valor === '' || !puedePisar(campo)) return;
        abonoForm[campo] = valor;
        puestos[campo] = valor;
    };
    poner('metodo_pago', l.metodo);
    poner('referencia', l.referencia);
    poner('fecha', l.fecha);
    poner('monto', l.monto_usd);
    poner('comentario', comentarioLeido(l));
    camposLeidos.value = puestos;
    lecturaIa.value = l;
    abonoForm.lectura_ia = JSON.stringify(l);
    avisoLectura.value = l.confianza === 'baja' ? 'Lectura con confianza baja: revisa cada dato contra la imagen.' : '';
}

// quitar la imagen deshace lo que la IA lleno y la persona no toco
function quitarComprobante() {
    abonoForm.comprobante = null;
    for (const campo of Object.keys(camposLeidos.value)) {
        if (esLeido(campo)) abonoForm[campo] = campo === 'fecha' ? today() : VALORES_INICIALES_ABONO[campo];
    }
    limpiarLectura();
}

// alerta de posible abono duplicado: el chequeo corre ANTES del submit real,
// solo para tipo=abono (ajuste_devolucion sigue su flujo normal, sin chequeo
// ni friccion). Si no hay match, se envia igual que siempre -- cero friccion
const verificandoDuplicado = ref(false);
const duplicadoInfo = ref(null);
// misma referencia en un abono vigente de cualquier cliente (comprobante reutilizado): mismo modal, misma confirmacion
const referenciaDuplicadaInfo = ref(null);
const modalDuplicadoAbierto = ref(false);

async function submitAbono() {
    abonoForm.tipo = esAjuste.value ? 'ajuste_devolucion' : 'abono';
    abonoForm.descripcion = esAjuste.value ? 'Ajuste / devolucion' : 'Abono';
    // un ajuste/devolucion nunca puede ir ligado a un plan -- el backend lo
    // rechaza (prohibited) si tipo no es abono
    abonoForm.plan_financiamiento_id = (!esAjuste.value && abonoForm.plan_financiamiento_id) || null;

    // una lectura IA que llegue despues de presionar Guardar ya no toca el formulario
    cancelarLectura();

    if (abonoForm.tipo === 'abono') {
        verificandoDuplicado.value = true;
        try {
            const { data } = await axios.post('/movimientos/verificar-duplicado-abono', {
                cliente_id: abonoForm.cliente_id,
                monto: abonoForm.monto,
                moneda: abonoForm.moneda,
                metodo_pago: abonoForm.metodo_pago,
                referencia: abonoForm.metodo_pago !== 'efectivo' ? abonoForm.referencia : null,
            });
            if (data.duplicado || data.referencia_duplicada) {
                duplicadoInfo.value = data.duplicado;
                referenciaDuplicadaInfo.value = data.referencia_duplicada ?? null;
                modalDuplicadoAbierto.value = true;
                verificandoDuplicado.value = false;
                return; // espera confirmacion explicita, no envia todavia
            }
        } catch {
            // si el chequeo falla, no bloquear el flujo normal -- sigue como
            // si no hubiera match (fail-open, nunca le impide al operador
            // registrar un abono legitimo por un error de red)
        }
        verificandoDuplicado.value = false;
    }

    enviarAbono(false);
}

function confirmarDuplicadoYEnviar() {
    modalDuplicadoAbierto.value = false;
    enviarAbono(true);
}

function cancelarDuplicado() {
    modalDuplicadoAbierto.value = false;
    duplicadoInfo.value = null;
    referenciaDuplicadaInfo.value = null;
}

function enviarAbono(duplicadoConfirmado) {
    abonoForm.transform((data) => ({ ...data, duplicado_confirmado: duplicadoConfirmado })).post('/movimientos', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            duplicadoInfo.value = null;
            referenciaDuplicadaInfo.value = null;
            limpiarLectura();
            abonoForm.reset();
            abonoForm.fecha = today();
            abonoForm.moneda = 'usd';
            abonoForm.metodo_pago = 'efectivo';
            abonoForm.referencia = '';
            // vuelve a preseleccionar el plan pendiente (si sigue habiendo uno
            // tras este abono) en vez de dejarlo vacio -- ver watch() de arriba
            abonoForm.plan_financiamiento_id = planesConCuotasPendientes.value[0]?.id ?? '';
            esAjuste.value = false;
            formMode.value = null;
        },
    });
}

const gestionForm = useForm({
    cliente_id: props.cliente.id,
    tipo: 'gestion',
    fecha: today(),
    fecha_prometida: '',
    descripcion: '',
    moneda: 'usd',
    tipo_contacto: 'llamada',
    comentario: '',
});

const tipoContactoLabel = { llamada: 'Llamada', whatsapp: 'WhatsApp', visita: 'Visita', otro: 'Otro' };

const aplicandoMoraId = ref(null);

function aplicarMora(plan) {
    aplicandoMoraId.value = plan.id;
    router.post(`/planes-financiamiento/${plan.id}/aplicar-mora`, {}, {
        preserveScroll: true,
        onFinish: () => { aplicandoMoraId.value = null; },
    });
}

const editandoMoraPlanId = ref(null);
const moraEditValor = ref('');
const moraEditError = ref('');

function abrirEditarMora(plan) {
    editandoMoraPlanId.value = plan.id;
    moraEditValor.value = plan.porcentaje_mora;
    moraEditError.value = '';
}

function guardarMora(plan) {
    router.patch(`/planes-financiamiento/${plan.id}/mora`, { porcentaje_mora: moraEditValor.value }, {
        preserveScroll: true,
        onSuccess: () => { editandoMoraPlanId.value = null; },
        onError: (errors) => { moraEditError.value = errors.porcentaje_mora ?? 'Error al guardar'; },
    });
}

function submitGestion() {
    gestionForm.descripcion = tipoContactoLabel[gestionForm.tipo_contacto];

    gestionForm.post('/movimientos', {
        preserveScroll: true,
        onSuccess: () => {
            gestionForm.reset();
            gestionForm.tipo = 'gestion';
            gestionForm.fecha = today();
            gestionForm.fecha_prometida = '';
            gestionForm.moneda = 'usd';
            gestionForm.tipo_contacto = 'llamada';
            formMode.value = null;
        },
    });
}

const editingMovId = ref(null);
const editTipo = ref('cargo');
const editEstadoValidacion = ref(null);
const editComprobanteUrlActual = ref(null);
const editComprobanteThumbUrlActual = ref(null);

const editForm = useForm({
    _method: 'put',
    fecha: '',
    descripcion: '',
    tipo_contacto: 'llamada',
    fecha_prometida: '',
    cantidad: '',
    precio_unitario: '',
    pendiente_entrega: false,
    modalidad_precio: 'divisa',
    plazo_meses: '',
    frecuencia_pago: 'mensual',
    monto: '',
    moneda: 'usd',
    tasa_cambio: '',
    metodo_pago: '',
    referencia: '',
    comentario: '',
    comprobante: null,
    foto_producto: null,
    motivo_edicion: '',
});

function openEditMov(m) {
    editForm.clearErrors();
    editForm.fecha = m.fecha;
    editForm.descripcion = m.descripcion;
    editForm.tipo_contacto = m.tipo_contacto ?? 'llamada';
    editForm.fecha_prometida = m.fecha_prometida ?? '';
    editForm.cantidad = m.cantidad ?? '';
    editForm.precio_unitario = m.precio_unitario ?? '';
    editForm.modalidad_precio = m.modalidad_precio ?? 'divisa';
    editForm.plazo_meses = m.plazo_meses ?? '';
    editForm.frecuencia_pago = m.frecuencia_pago ?? 'mensual';
    editForm.monto = (m.tipo === 'cargo' || m.tipo === 'gestion') ? '' : m.monto;
    editForm.moneda = m.moneda;
    editForm.tasa_cambio = m.tasa_cambio ?? '';
    // sin metodo se queda vacio (antes se inyectaba 'efectivo' al editar una compra que no tenia)
    editForm.metodo_pago = m.metodo_pago ?? '';
    editForm.referencia = m.referencia ?? '';
    editForm.comentario = m.comentario ?? '';
    editForm.comprobante = null;
    editForm.foto_producto = null;
    editForm.pendiente_entrega = m.pendiente_entrega ?? false;
    editForm.motivo_edicion = '';
    editTipo.value = m.tipo;
    editingMovId.value = m.id;
    editEstadoValidacion.value = estadoValidacionEfectivo(m);
    editComprobanteUrlActual.value = m.comprobante_url ?? null;
    editComprobanteThumbUrlActual.value = m.comprobante_thumb_url ?? null;
    formMode.value = 'editar';
    formSnapshot.value = serializarDatos(editForm.data());
}

function toggleValidacion() {
    router.patch(`/movimientos/${editingMovId.value}/validacion`, {}, {
        preserveScroll: true,
        onSuccess: () => {
            editEstadoValidacion.value = editEstadoValidacion.value === 'pendiente' ? 'validado' : 'pendiente';
        },
    });
}

function dotValidacion(estado) {
    if (estado === 'pendiente') return 'bg-amber-500';
    if (estado === 'validado') return 'bg-green-500';
    return null;
}

const editComprobanteHeicError = ref('');
const editFotoProductoHeicError = ref('');

async function onEditComprobanteChange(archivos) {
    editComprobanteHeicError.value = '';
    const convertido = await convertirHeicSiEsNecesario(archivos[0] ?? null);
    if (convertido === null) {
        editComprobanteHeicError.value = MENSAJE_HEIC_FALLO;
        return;
    }
    editForm.comprobante = await comprimirImagenSiEsNecesario(convertido);
}

async function onEditFotoProductoChange(archivos) {
    editFotoProductoHeicError.value = '';
    const convertido = await convertirHeicSiEsNecesario(archivos[0] ?? null);
    if (convertido === null) {
        editFotoProductoHeicError.value = MENSAJE_HEIC_FALLO;
        return;
    }
    editForm.foto_producto = await comprimirImagenSiEsNecesario(convertido);
}

function submitEditMov() {
    if (editTipo.value === 'gestion') {
        editForm.descripcion = tipoContactoLabel[editForm.tipo_contacto];
    }

    // PHP never parses multipart bodies on a real PUT verb, so this form (it carries
    // optional file inputs) must POST with _method spoofing instead of using .put().
    editForm.post(`/movimientos/${editingMovId.value}`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            editingMovId.value = null;
            editEstadoValidacion.value = null;
            formMode.value = null;
        },
    });
}

const imgErrores = ref({});

function onImgError(key) {
    imgErrores.value[key] = true;
}

const motivoAbierto = ref(null);

function toggleMotivo(id) {
    motivoAbierto.value = motivoAbierto.value === id ? null : id;
}

const detalleAbierto = ref(null);

function toggleDetalle(id) {
    detalleAbierto.value = detalleAbierto.value === id ? null : id;
}

function cancelForms() {
    cargoForm.clearErrors();
    abonoForm.clearErrors();
    gestionForm.clearErrors();
    editForm.clearErrors();
    editingMovId.value = null;
    editEstadoValidacion.value = null;
    formMode.value = null;
}

// File no serializa via JSON.stringify a algo comparable (dos File distintos dan
// "{}" ambos) -- se reduce a nombre+tamaño para que el snapshot detecte un archivo
// nuevo seleccionado sin falsos positivos entre aperturas.
function serializarDatos(datos) {
    const limpio = {};
    for (const [key, val] of Object.entries(datos)) {
        limpio[key] = val instanceof File ? `${val.name}:${val.size}` : val;
    }
    return JSON.stringify(limpio);
}

const formSnapshot = ref('');

function abrirCargo() {
    formMode.value = 'cargo';
    formSnapshot.value = serializarDatos(cargoForm.data());
}

function abrirAbono() {
    formMode.value = 'abono';
    formSnapshot.value = serializarDatos({ ...abonoForm.data(), esAjuste: esAjuste.value });
}

function abrirGestion() {
    formMode.value = 'gestion';
    formSnapshot.value = serializarDatos(gestionForm.data());
}

// accion rapida del Home (?accion=abono|cargo|gestion) autoabre el modal
// correspondiente al llegar a la ficha
onMounted(() => {
    const accion = new URLSearchParams(window.location.search).get('accion');
    if (accion === 'abono') abrirAbono();
    else if (accion === 'cargo') abrirCargo();
    else if (accion === 'gestion') abrirGestion();
});

function datosFormActivo() {
    if (formMode.value === 'cargo') return cargoForm.data();
    if (formMode.value === 'abono') return { ...abonoForm.data(), esAjuste: esAjuste.value };
    if (formMode.value === 'gestion') return gestionForm.data();
    if (formMode.value === 'editar') return editForm.data();
    return null;
}

function hayCambiosSinGuardar() {
    const datos = datosFormActivo();
    if (!datos) return false;
    return serializarDatos(datos) !== formSnapshot.value;
}

const mostrarConfirmarDescarte = ref(false);

function intentarCerrar() {
    if (hayCambiosSinGuardar()) {
        mostrarConfirmarDescarte.value = true;
    } else {
        cancelForms();
    }
}

function confirmarDescarte() {
    mostrarConfirmarDescarte.value = false;
    cancelForms();
}

function cancelarDescarte() {
    mostrarConfirmarDescarte.value = false;
}

const eliminandoMovId = ref(null);
const movimientoAEliminar = ref(null);
const eliminarMovPaso = ref(1);
const motivoEliminacionMov = ref('');
const eliminandoMovProcesando = ref(false);

// paso 1: confirmacion explicita de que la accion es ELIMINAR (no editar) --
// incidente real donde un usuario elimino movimientos creyendo que los
// editaba, mismo patron de 2 pasos ya usado para eliminar cliente
function confirmarEliminarMov(m) {
    eliminandoMovId.value = m.id;
    movimientoAEliminar.value = m;
    eliminarMovPaso.value = 1;
    motivoEliminacionMov.value = '';
}

function avanzarEliminarMov() {
    eliminarMovPaso.value = 2;
}

function cancelarEliminarMov() {
    eliminandoMovId.value = null;
    movimientoAEliminar.value = null;
    eliminarMovPaso.value = 1;
    motivoEliminacionMov.value = '';
}

function confirmarYEliminarMov() {
    eliminandoMovProcesando.value = true;
    router.delete(`/movimientos/${eliminandoMovId.value}`, {
        data: { motivo: motivoEliminacionMov.value },
        preserveScroll: true,
        onFinish: () => {
            eliminandoMovProcesando.value = false;
        },
        onSuccess: () => {
            eliminandoMovId.value = null;
            motivoEliminacionMov.value = '';
        },
    });
}

// Safari iOS arrastra los overlays position:fixed si el body de fondo sigue
// siendo pannable -- ninguno de los 8 modales de esta pagina bloqueaba scroll
// (a diferencia de Components/Modal.vue, que si lo hace). Un solo computed
// cubre los 8: formMode no-null son 4 (cargo/abono/gestion/editar), el resto
// un booleano/id cada uno.
// mismo tratamiento que Taller/Show.vue (abrirFoto): comprobante + foto de
// producto de UN MISMO movimiento se abren como grupo navegable (izq/der) si
// ambos existen -- un solo componente, un solo estandar de visualizacion en
// todo el sistema, nunca una imagen suelta sin carrusel cuando hay mas de una
// relacionada
const fotoModalUrls = ref([]);
const fotoModalIndice = ref(0);

function abrirFotoMovimiento(m, tipoClicado) {
    // comprobante en PDF: se abre como PDF (pestaña nueva o hoja de compartir en la PWA de iOS), no en el lightbox
    if (tipoClicado === 'comprobante' && m.comprobante_es_pdf) {
        abrirPdfGuardado(m.comprobante_url, `comprobante-${m.id}.pdf`);
        return;
    }
    const comprobanteImagen = m.comprobante_es_pdf ? null : m.comprobante_url;
    const fotos = [];
    let indice = 0;
    if (comprobanteImagen) fotos.push(comprobanteImagen);
    if (m.producto_url) fotos.push(m.producto_url);
    if (tipoClicado === 'producto' && comprobanteImagen && m.producto_url) indice = 1;
    fotoModalUrls.value = fotos;
    fotoModalIndice.value = indice;
}

const algunModalAbierto = computed(() => formMode.value !== null
    || mostrarConfirmarDescarte.value
    || editandoCliente.value
    || eliminandoCliente.value
    || eliminandoMovId.value !== null);

let overflowBodyPrevio = null;

watch(algunModalAbierto, (abierto) => {
    if (abierto) {
        overflowBodyPrevio = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
    } else {
        document.body.style.overflow = overflowBodyPrevio ?? '';
    }
});
</script>

<template>
    <Head :title="cliente.nombre" />

    <div class="-m-4 flex flex-col gap-4 bg-crema p-4 md:-m-6 md:p-6">
    <div class="mx-auto flex w-full max-w-3xl flex-col gap-4">
        <div class="flex items-center justify-between gap-2">
            <BackButton href="/clientes" label="Clientes" />
            <Link
                v-if="siguienteClienteId"
                :href="`/clientes/${siguienteClienteId}`"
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

        <div class="rounded-card bg-white p-4 shadow-card">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="flex items-center gap-3">
                    <UserAvatar :nombre="cliente.nombre" size="md" />
                    <div>
                        <p class="font-medium text-kredix-negro">{{ cliente.nombre }}</p>
                        <p class="text-sm text-kredix-gris">{{ formatPhoneDisplay(cliente.telefono) }}</p>
                        <p v-if="cliente.direccion" class="text-sm text-kredix-gris">{{ cliente.direccion }}</p>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <label class="text-xs text-kredix-gris">Atendido por</label>
                    <select
                        :value="cliente.usuario_responsable_id ?? ''"
                        class="min-h-9 min-w-0 rounded-lg border border-gray-300 px-2 text-sm text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                        @change="cambiarResponsable"
                    >
                        <option value="">Sin asignar</option>
                        <option v-for="u in usuarios" :key="u.id" :value="u.id">{{ u.name }}</option>
                    </select>
                    <button type="button" title="Buscar en Eventos" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100 disabled:opacity-50" :disabled="buscandoEnEventos" @click="buscarEnEventos">
                        <Link2 :size="16" />
                    </button>
                    <button type="button" title="Editar cliente" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="abrirEditarCliente">
                        <Pencil :size="16" />
                    </button>
                    <button type="button" title="Eliminar cliente" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-rojo active:bg-gray-100" @click="confirmarEliminarCliente">
                        <Trash2 :size="16" />
                    </button>
                </div>
            </div>
        </div>

        <!-- Herramienta de triage retirada el 2026-10-01 tras decision de
             negocio sobre cartera en revision (antes: nota cruzada cuando el
             telefono coincidia con un registro soft-deleted con saldo) -->

        <!-- saldo pendiente: elemento hero de la ficha, deliberadamente sin
             encapsular en una card generica igual a las demas -->
        <div class="px-1">
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <div>
                    <p class="text-xs text-marino/70">Saldo pendiente</p>
                    <p
                        class="tabular-nums text-5xl font-medium leading-tight"
                        :class="saldoPendiente > 0 ? 'text-mora-text' : (saldoPendiente < 0 ? 'text-abono-text' : 'text-marino')"
                    >
                        {{ formatMoney(saldoPendiente) }}
                    </p>
                    <p class="mt-1 text-sm text-marino/70">Total cobrado: <span class="tabular-nums font-medium text-marino">{{ formatMoney(totalCobrado) }}</span></p>
                    <p v-if="tieneCargoBcvActivo" class="mt-1.5 text-xs font-medium text-amber-700">⚠ Incluye montos en BCV — sujeto a fluctuacion cambiaria</p>

                    <div class="mt-3">
                        <p class="text-xs text-marino/70">
                            Otorgado: <span class="tabular-nums font-medium text-marino">{{ formatMoney(totalOtorgado) }}</span>
                            · Cobrado: <span class="tabular-nums font-medium text-abono-text">{{ formatMoney(totalCobrado) }}</span>
                            ({{ porcentajeCobrado }}%)
                        </p>
                        <div class="mt-1 h-2 w-full overflow-hidden rounded-full bg-white">
                            <div class="h-full rounded-full bg-abono-fill" :style="{ width: anchoBarraCobrado + '%' }"></div>
                        </div>
                    </div>
                </div>

                <div class="flex h-full flex-col justify-center whitespace-nowrap rounded-card bg-white p-4 shadow-card-sm md:w-fit md:justify-self-end md:text-right">
                    <template v-if="Number(saldoPendiente) <= 0">
                        <p class="text-xs text-kredix-gris">Cuenta</p>
                        <p class="text-2xl font-bold text-kredix-negro">Sin saldo pendiente</p>
                    </template>
                    <template v-else>
                        <p class="text-xs text-kredix-gris">Ultimo abono</p>
                        <p class="text-2xl font-bold text-kredix-negro">{{ ultimoAbonoFecha ? formatFecha(ultimoAbonoFecha) : 'Nunca' }}</p>
                        <p class="mt-0.5 text-sm font-medium" :class="ultimoAbonoFecha ? colorDias(diasSinAbonar) : 'text-kredix-gris'">
                            {{ ultimoAbonoFecha ? `hace ${Math.round(diasSinAbonar)} dias` : 'sin abonos registrados' }}
                        </p>
                    </template>
                </div>
            </div>

            <div class="mt-3 flex flex-wrap gap-2">
                <WhatsappCobranza
                    :cliente-id="cliente.id"
                    :telefono="cliente.telefono"
                    :datos="whatsappCobranza"
                    @gestion-anotada="router.reload({ preserveScroll: true })"
                />
                <button
                    type="button"
                    class="flex min-h-11 w-fit items-center justify-center gap-1.5 rounded-2xl bg-white px-3 text-sm font-medium text-kredix-negro shadow-card-sm active:scale-95 disabled:cursor-not-allowed disabled:opacity-50"
                    :disabled="bloquesEnvio.length === 0"
                    :title="bloquesEnvio.length === 0 ? 'Este cliente no tiene datos para imprimir' : ''"
                    data-imprimir-envio
                    @click="imprimirDatosEnvio"
                >
                    <Printer :size="16" />
                    Imprimir datos de envío
                </button>
                <button
                    type="button"
                    class="flex min-h-11 w-fit items-center justify-center gap-1.5 rounded-2xl bg-white px-3 text-sm font-medium text-kredix-negro shadow-card-sm active:scale-95"
                    @click="abrirPdf"
                >
                    <FileText :size="16" />
                    Estado de cuenta
                </button>
                <button
                    type="button"
                    title="Descargar el PDF al dispositivo"
                    class="flex min-h-11 w-fit items-center justify-center gap-1.5 rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro active:bg-gray-100"
                    @click="descargarPdf"
                >
                    <Download :size="16" />
                    Descargar
                </button>
            </div>

            <button
                type="button"
                class="mt-3 flex min-h-9 w-fit items-center gap-1 rounded-lg border border-gray-300 px-3 text-xs font-medium text-kredix-gris active:bg-gray-100"
                :aria-expanded="mostrarMensajePdf"
                @click="mostrarMensajePdf = !mostrarMensajePdf"
            >
                Personalizar mensaje del PDF
                <ChevronDown :size="14" class="transition-transform" :class="mostrarMensajePdf ? 'rotate-180' : ''" />
            </button>
            <div v-if="mostrarMensajePdf" class="mt-1 flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Mensaje personalizado para el PDF <span class="font-normal text-kredix-gris">(opcional)</span></label>
                <textarea
                    v-model="mensajePdfForm.mensaje_pdf"
                    rows="2"
                    class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                ></textarea>
                <p v-if="mensajePdfForm.errors.mensaje_pdf" class="text-sm text-kredix-rojo">{{ mensajePdfForm.errors.mensaje_pdf }}</p>
                <div class="flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="guardarMensajePdf">
                        Guardar mensaje
                    </button>
                    <button v-if="mensajePdfForm.mensaje_pdf" type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="borrarMensajePdf">
                        Borrar
                    </button>
                </div>
            </div>
        </div>

        <div v-if="cliente.notas" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800">
            <p class="font-medium uppercase">Notas</p>
            <p class="mt-0.5 whitespace-pre-wrap">{{ cliente.notas }}</p>
        </div>

        <div v-if="cliente.contacto_alterno_nombre || cliente.contacto_alterno_telefono" class="rounded-xl border border-[#e3e8ee] bg-white p-3 text-sm shadow-[0_1px_3px_rgba(0,55,112,0.08)]">
            <p class="text-xs font-medium uppercase text-kredix-gris">Contacto alterno</p>
            <p v-if="cliente.contacto_alterno_nombre" class="mt-0.5 text-kredix-negro">{{ cliente.contacto_alterno_nombre }}</p>
            <p v-if="cliente.contacto_alterno_telefono" class="text-kredix-gris">{{ formatPhoneDisplay(cliente.contacto_alterno_telefono) }}</p>
            <a
                v-if="waLinkAlterno"
                :href="waLinkAlterno"
                target="_blank"
                rel="noopener"
                class="mt-1.5 flex min-h-9 w-fit items-center gap-1.5 rounded-lg border border-green-600 px-3 text-xs font-medium text-green-700 active:bg-green-50"
            >
                <MessageCircle :size="14" />
                WhatsApp
            </a>
        </div>

        <div v-if="planesFinanciamiento.length > 0" class="flex flex-col gap-3">
            <h2 class="text-lg font-semibold text-kredix-negro">Plan de financiamiento</h2>
            <div v-for="plan in planesFinanciamiento" :key="plan.id" class="flex flex-col gap-2 rounded-xl border border-[#e3e8ee] bg-white p-3 shadow-[0_1px_3px_rgba(0,55,112,0.08)]">
                <p class="text-sm font-medium text-kredix-negro">
                    {{ plan.descripcion }} — <span class="tabular-nums">{{ formatMoney(plan.monto_total) }}</span> ({{ formatFecha(plan.fecha) }})
                </p>
                <div v-if="editandoMoraPlanId !== plan.id" class="flex items-center gap-1">
                    <p class="text-xs text-kredix-gris">Inicial <span class="tabular-nums">{{ formatMoney(plan.monto_inicial) }}</span> · mora {{ plan.porcentaje_mora }}%</p>
                    <button type="button" title="Editar mora" class="flex min-h-9 min-w-9 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="abrirEditarMora(plan)">
                        <Pencil :size="14" />
                    </button>
                </div>
                <div v-else class="flex flex-wrap items-center gap-2">
                    <label class="text-xs text-kredix-gris">Porcentaje de mora</label>
                    <input v-model="moraEditValor" type="number" step="0.01" min="0" max="100" class="min-h-9 w-24 rounded-lg border border-gray-300 px-2 text-sm text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <button type="button" class="min-h-9 rounded-lg bg-kredix-negro px-3 text-sm font-medium text-white active:opacity-80" @click="guardarMora(plan)">Guardar</button>
                    <button type="button" class="min-h-9 rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="editandoMoraPlanId = null">Cancelar</button>
                    <p v-if="moraEditError" class="w-full text-sm text-kredix-rojo">{{ moraEditError }}</p>
                </div>

                <div class="flex flex-col gap-1.5">
                    <div v-for="cuota in plan.cuotas" :key="cuota.id" class="flex items-center justify-between gap-2 text-sm">
                        <span class="text-kredix-negro">Cuota {{ cuota.numero }} — <span class="tabular-nums">{{ formatMoney(cuota.monto_pactado) }}</span> — {{ formatFecha(cuota.fecha_vencimiento) }}</span>
                        <span
                            class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="{
                                'bg-green-100 text-green-700': cuota.estado === 'cubierta',
                                'bg-amber-100 text-amber-700': cuota.estado === 'parcial',
                                'bg-kredix-rojo/10 text-kredix-rojo': cuota.estado === 'vencida',
                                'bg-gray-100 text-kredix-gris': cuota.estado === 'pendiente',
                            }"
                        >
                            {{ cuota.estado }}<template v-if="cuota.estado === 'parcial' || cuota.estado === 'vencida'"> (<span class="tabular-nums">{{ formatMoney(cuota.monto_abonado) }}</span> de <span class="tabular-nums">{{ formatMoney(cuota.monto_pactado) }}</span>)</template>
                        </span>
                    </div>
                </div>

                <div v-if="plan.tiene_cuota_vencida && !plan.aplicado_mora" class="flex flex-col gap-2 rounded-lg bg-kredix-rojo/10 p-3 sm:flex-row sm:items-center sm:justify-between">
                    <p class="text-sm font-medium text-kredix-rojo">Cuota vencida — aplicar mora del {{ plan.porcentaje_mora }}%</p>
                    <button
                        type="button"
                        class="min-h-11 shrink-0 rounded-lg bg-kredix-rojo px-4 text-sm font-semibold text-white disabled:opacity-60"
                        :disabled="aplicandoMoraId === plan.id"
                        @click="aplicarMora(plan)"
                    >
                        Aplicar mora
                    </button>
                </div>
            </div>
        </div>

        <div v-if="compromisosCuotas.length > 0" class="flex flex-col gap-3">
            <div>
                <h2 class="text-lg font-semibold text-kredix-negro">Compromisos de cuotas</h2>
                <p class="text-xs text-kredix-gris">
                    Reconstruccion visual, no es un registro contable — ningun abono queda vinculado a una cuota especifica.
                </p>
            </div>
            <div v-for="cargo in compromisosCuotas" :key="cargo.cargo_id" class="rounded-xl border border-[#e3e8ee] bg-white p-3 shadow-[0_1px_3px_rgba(0,55,112,0.08)]">
                <p class="text-sm font-medium text-kredix-negro">{{ cargo.descripcion }} — <span class="tabular-nums">{{ formatMoney(cargo.monto_total) }}</span> ({{ formatFecha(cargo.fecha) }})</p>
                <div class="mt-2 flex flex-col gap-1.5">
                    <div v-for="cuota in cargo.cuotas" :key="cuota.numero_cuota" class="flex items-center justify-between gap-2 text-sm">
                        <span class="text-kredix-negro">Cuota {{ cuota.numero_cuota }} — <span class="tabular-nums">{{ formatMoney(cuota.monto_sugerido) }}</span> — {{ formatFecha(cuota.fecha_esperada) }}</span>
                        <span
                            class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium"
                            :class="{
                                'bg-green-100 text-green-700': cuota.estado === 'cubierta',
                                'bg-amber-100 text-amber-700': cuota.estado === 'parcial',
                                'bg-gray-100 text-kredix-gris': cuota.estado === 'pendiente',
                            }"
                        >
                            {{ cuota.estado }}<template v-if="cuota.estado === 'parcial'"> (<span class="tabular-nums">{{ formatMoney(cuota.monto_aplicado) }}</span> de <span class="tabular-nums">{{ formatMoney(cuota.monto_sugerido) }}</span>)</template>
                        </span>
                    </div>
                </div>
            </div>
        </div>

        <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <h2 class="text-lg font-semibold text-kredix-negro">Movimientos</h2>
            <div v-if="!formMode" class="grid grid-cols-2 gap-2 md:flex md:flex-wrap">
                <button type="button" class="flex min-h-11 items-center justify-center rounded-lg bg-kredix-negro px-4 text-sm font-medium text-white active:opacity-80" @click="abrirCargo">
                    + Nueva compra
                </button>
                <button type="button" class="flex min-h-11 items-center justify-center rounded-lg bg-green-600 px-4 text-sm font-medium text-white active:opacity-80" @click="abrirAbono">
                    + Nuevo abono
                </button>
                <button type="button" class="col-span-2 flex min-h-11 items-center justify-center gap-1.5 rounded-lg bg-[#1496BE] px-4 text-sm font-medium text-white active:bg-[#0F7A99] md:col-span-1" @click="abrirGestion">
                    <NotebookPen :size="16" />
                    Anotar gestión
                </button>
            </div>
        </div>

        <div v-if="!formMode" class="fixed bottom-[calc(var(--nav-h)+1rem)] right-4 z-20 flex flex-col items-end gap-2 lg:bottom-6 lg:right-6">
            <template v-if="fabAbierto">
                <button type="button" class="flex min-h-11 items-center justify-center rounded-full bg-green-600 px-4 text-sm font-medium text-white shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)] active:opacity-80" @click="fabAbierto = false; abrirAbono()">
                    + Nuevo abono
                </button>
                <button type="button" class="flex min-h-11 items-center justify-center rounded-full bg-kredix-negro px-4 text-sm font-medium text-white shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)] active:opacity-80" @click="fabAbierto = false; abrirCargo()">
                    + Nueva compra
                </button>
            </template>
            <button
                type="button"
                aria-label="Acceso rapido: nuevo movimiento"
                class="flex h-14 w-14 items-center justify-center rounded-full bg-kredix-rojo text-white shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)] active:opacity-80"
                @click="fabAbierto = !fabAbierto"
            >
                <Plus :size="24" class="transition-transform" :class="fabAbierto ? 'rotate-45' : ''" />
            </button>
        </div>

        <div v-if="formMode === 'cargo'" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4" @click.self="intentarCerrar">
        <form class="mx-auto grid k-modal-card w-full max-w-lg grid-cols-1 gap-3 overflow-y-auto rounded-card bg-white p-4 shadow-card-lg md:grid-cols-2" @submit.prevent="submitCargo">
            <div class="flex items-center justify-between md:col-span-2">
                <h2 class="font-medium text-kredix-negro">Nueva compra</h2>
                <button type="button" aria-label="Cerrar" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="intentarCerrar">
                    <X :size="18" />
                </button>
            </div>

            <div class="flex flex-col gap-1 md:col-span-2">
                <label class="text-sm font-medium text-kredix-negro">Fecha</label>
                <input v-model="cargoForm.fecha" type="date" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none md:w-1/2" />
            </div>

            <div v-for="(producto, i) in cargoForm.productos" :key="i" class="flex flex-col gap-2 rounded-lg bg-gray-50 p-3 md:col-span-2">
                <div class="flex items-center justify-between">
                    <p class="text-xs font-medium uppercase text-kredix-gris">Producto {{ i + 1 }}</p>
                    <button v-if="i > 0" type="button" class="min-h-9 rounded-lg border border-kredix-rojo px-2 text-sm font-medium text-kredix-rojo active:bg-red-50" @click="quitarProducto(i)">Quitar</button>
                </div>
                <div class="relative flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Descripcion</label>
                    <input
                        v-model="producto.descripcion"
                        type="text"
                        placeholder="ej: Bicicleta Factor Monza"
                        class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                        @input="buscarSugerenciasProducto(i)"
                        @focus="buscarSugerenciasProducto(i)"
                        @blur="sugerenciaProductoIndex = null"
                    />
                    <ul
                        v-if="sugerenciaProductoIndex === i && sugerenciasProducto.length > 0"
                        class="absolute top-full z-10 mt-1 w-full rounded-lg border border-[#e3e8ee] bg-white shadow-card-lg"
                    >
                        <li v-for="s in sugerenciasProducto" :key="s.nombre">
                            <button
                                type="button"
                                class="block min-h-11 w-full px-3 py-2 text-left text-sm text-kredix-negro active:bg-gray-100"
                                @mousedown.prevent="elegirSugerenciaProducto(i, s)"
                            >
                                {{ s.nombre }}<span v-if="s.lleva_serial" class="ml-2 text-xs text-kredix-gris">· lleva serial</span>
                            </button>
                        </li>
                    </ul>
                    <p v-if="cargoForm.errors[`productos.${i}.descripcion`]" class="text-sm text-kredix-rojo">{{ cargoForm.errors[`productos.${i}.descripcion`] }}</p>
                </div>
                <div class="flex gap-2">
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Cantidad</label>
                        <input v-model="producto.cantidad" type="number" step="0.01" min="0" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" @input="actualizarSugerencia" />
                        <p v-if="cargoForm.errors[`productos.${i}.cantidad`]" class="text-sm text-kredix-rojo">{{ cargoForm.errors[`productos.${i}.cantidad`] }}</p>
                    </div>
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Precio unit.</label>
                        <input v-model="producto.precio_unitario" type="number" step="0.01" min="0" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" @input="actualizarSugerencia" />
                        <p v-if="cargoForm.errors[`productos.${i}.precio_unitario`]" class="text-sm text-kredix-rojo">{{ cargoForm.errors[`productos.${i}.precio_unitario`] }}</p>
                    </div>
                </div>
                <label class="flex min-h-11 items-center gap-3 text-sm text-kredix-negro">
                    <input v-model="producto.pendiente_entrega" type="checkbox" class="h-6 w-6 shrink-0" />
                    Aún no entregado (apartado)
                </label>
                <label class="flex min-h-11 items-center gap-3 text-sm text-kredix-negro">
                    <input v-model="producto.lleva_serial" type="checkbox" class="h-6 w-6 shrink-0" />
                    Lleva serial (garantía)
                </label>
                <div v-if="producto.lleva_serial" class="flex flex-col gap-2">
                    <p v-if="producto.seriales.length === 0" class="text-sm text-amber-700">Indica la cantidad (unidades enteras) para ingresar los seriales.</p>
                    <div v-for="(_, j) in producto.seriales" :key="j" class="flex flex-col gap-1">
                        <label :for="`serial-${i}-${j}`" class="text-sm font-medium text-kredix-negro">Serial {{ producto.seriales.length > 1 ? `de la unidad ${j + 1}` : '' }}</label>
                        <input
                            :id="`serial-${i}-${j}`"
                            v-model="producto.seriales[j]"
                            type="text"
                            autocapitalize="characters"
                            autocomplete="off"
                            placeholder="Número de serie"
                            class="min-h-11 rounded-lg border border-gray-300 px-3 text-base uppercase text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                        />
                        <p v-if="cargoForm.errors[`productos.${i}.seriales.${j}`]" class="text-sm text-kredix-rojo">{{ cargoForm.errors[`productos.${i}.seriales.${j}`] }}</p>
                    </div>
                    <p v-if="cargoForm.errors[`productos.${i}.seriales`]" class="text-sm text-kredix-rojo">{{ cargoForm.errors[`productos.${i}.seriales`] }}</p>
                </div>
            </div>

            <div v-if="lectorIa && cargoForm.productos.some((p) => p.lleva_serial && p.seriales.length)" class="flex flex-col gap-1 md:col-span-2">
                <LectorSerialesFoto @aplicar="repartirSerialesLeidos" />
                <p v-if="serialesSobrantes.length" class="text-sm text-amber-800" data-seriales-sobrantes>Sobran (no hay más unidades): {{ serialesSobrantes.join(', ') }}</p>
                <p v-if="cargoForm.archivo_seriales" class="text-xs text-kredix-gris">El archivo de seriales se guardará en Documentos de esta compra.</p>
                <p v-if="cargoForm.errors.archivo_seriales" class="text-sm text-kredix-rojo">{{ cargoForm.errors.archivo_seriales }}</p>
            </div>

            <div class="flex justify-end md:col-span-2">
                <button
                    type="button"
                    class="flex min-h-11 items-center gap-1.5 rounded-full bg-[#1496BE] px-4 text-sm font-medium text-white active:bg-[#0F7A99]"
                    @click="agregarProducto"
                >
                    <Plus :size="16" />
                    Agregar otro producto
                </button>
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Modalidad de precio</label>
                <div class="flex gap-4">
                    <label class="flex items-center gap-1 text-sm text-kredix-negro">
                        <input v-model="cargoForm.modalidad_precio" type="radio" value="divisa" class="h-4 w-4" />
                        Divisa
                    </label>
                    <label class="flex items-center gap-1 text-sm text-kredix-negro">
                        <input v-model="cargoForm.modalidad_precio" type="radio" value="bcv" class="h-4 w-4" />
                        BCV
                    </label>
                </div>
                <p v-if="faltaTasaBcv" class="text-sm text-amber-600">Falta tasa BCV para este registro</p>
            </div>

            <!-- puente ActivoPOS: texto fijo, sin consultar ActivoPOS. El inventario vive alla -->
            <p v-if="puenteActivoPos || cargoForm.productos.some((p) => p.lleva_serial)" data-aviso-activopos class="rounded-lg border border-sky-200 bg-sky-50 px-3 py-2 text-sm text-sky-900 md:col-span-2">
                Si este producto está en el inventario de ActivoPOS, véndelo allá: aquí no descuenta stock.
            </p>

            <div class="rounded-lg bg-gray-100 px-3 py-2 text-sm text-kredix-negro md:col-span-2">Monto: <span class="tabular-nums font-semibold">{{ formatMoney(montoCargo) }}</span></div>

            <label class="flex min-h-11 items-center gap-3 rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro md:col-span-2">
                <input v-model="cargoForm.es_contado" type="checkbox" class="h-6 w-6 shrink-0" @change="cargoForm.es_financiada = false" />
                De contado (pago completo)
            </label>

            <template v-if="cargoForm.es_contado">
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Método de pago</label>
                    <select v-model="cargoForm.metodo_pago_inicial" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option value="efectivo">Efectivo</option>
                        <option value="zelle">Zelle</option>
                        <option value="binance">Binance</option>
                        <option value="transferencia">Transferencia</option>
                        <option value="pago_movil">Pago movil</option>
                        <option value="bancamiga_divisa">Bancamiga divisa</option>
                        <option value="punto_venta">Punto de venta</option>
                    </select>
                    <p v-if="cargoForm.errors.metodo_pago_inicial" class="text-sm text-kredix-rojo">{{ cargoForm.errors.metodo_pago_inicial }}</p>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 text-sm text-kredix-negro">
                    Se registra el cargo y un pago por <span class="font-medium tabular-nums">{{ formatMoney(montoCargo) }}</span>. Sin plan ni cuotas; el saldo queda en cero.
                </div>
            </template>

            <template v-if="!cargoForm.es_contado">
            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">
                    Plazo (meses)
                    <span v-if="plazoSugerido" class="font-normal text-kredix-gris">- sugerido {{ plazoSugerido }}</span>
                </label>
                <input v-model="cargoForm.plazo_meses" type="number" min="1" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                <p v-if="cargoForm.errors.plazo_meses" class="text-sm text-kredix-rojo">{{ cargoForm.errors.plazo_meses }}</p>
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Frecuencia</label>
                <select v-model="cargoForm.frecuencia_pago" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                    <option value="semanal">Semanal</option>
                    <option value="quincenal">Quincenal</option>
                    <option value="mensual">Mensual</option>
                </select>
            </div>
            </template>

            <div class="flex flex-col gap-1 md:col-span-2">
                <label class="text-sm font-medium text-kredix-negro">Foto del producto <span class="font-normal text-kredix-gris">(opcional{{ cargoForm.productos.length > 1 ? ', se adjunta al primer producto' : '' }})</span></label>
                <FotoInput :archivo="cargoForm.foto_producto" @elegidos="onFotoProductoChange" @quitar="cargoForm.foto_producto = null" />
                <p v-if="fotoProductoHeicError" class="text-sm text-kredix-rojo">{{ fotoProductoHeicError }}</p>
                <p v-if="cargoForm.errors.foto_producto" class="text-sm text-kredix-rojo">{{ cargoForm.errors.foto_producto }}</p>
            </div>

            <label v-if="!cargoForm.es_contado" class="flex min-h-11 items-center gap-3 text-sm font-medium text-kredix-negro md:col-span-2">
                <input v-model="cargoForm.es_financiada" type="checkbox" class="h-6 w-6 shrink-0" />
                ¿Es una venta financiada?
            </label>

            <template v-if="cargoForm.es_financiada">
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Monto inicial</label>
                    <input v-model="cargoForm.monto_inicial" type="number" step="0.01" min="0" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="cargoForm.errors.monto_inicial" class="text-sm text-kredix-rojo">{{ cargoForm.errors.monto_inicial }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Metodo de pago (inicial)</label>
                    <select v-model="cargoForm.metodo_pago_inicial" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option value="efectivo">Efectivo</option>
                        <option value="zelle">Zelle</option>
                        <option value="binance">Binance</option>
                        <option value="transferencia">Transferencia</option>
                        <option value="pago_movil">Pago movil</option>
                        <option value="bancamiga_divisa">Bancamiga divisa</option>
                        <option value="punto_venta">Punto de venta</option>
                    </select>
                    <p v-if="cargoForm.errors.metodo_pago_inicial" class="text-sm text-kredix-rojo">{{ cargoForm.errors.metodo_pago_inicial }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Numero de cuotas</label>
                    <input v-model="cargoForm.numero_cuotas_financiamiento" type="number" min="1" max="36" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="cargoForm.errors.numero_cuotas_financiamiento" class="text-sm text-kredix-rojo">{{ cargoForm.errors.numero_cuotas_financiamiento }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Porcentaje de mora</label>
                    <input v-model="cargoForm.porcentaje_mora" type="number" step="0.01" min="0" max="100" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="cargoForm.errors.porcentaje_mora" class="text-sm text-kredix-rojo">{{ cargoForm.errors.porcentaje_mora }}</p>
                </div>
                <div class="rounded-lg bg-gray-50 p-3 text-sm text-kredix-negro md:col-span-2">
                    Financiar <span class="font-medium tabular-nums">{{ formatMoney(montoAFinanciar) }}</span>
                    en {{ cargoForm.numero_cuotas_financiamiento || 1 }} cuotas de
                    <span class="font-medium tabular-nums">{{ formatMoney(montoPorCuotaAprox) }}</span> aprox.
                    <span class="text-xs text-kredix-gris">(el servidor calcula el monto exacto de cada cuota al guardar)</span>
                </div>
            </template>

            <div class="k-modal-pie mt-1 flex gap-2 md:col-span-2">
                <button type="button" class="min-h-11 flex-1 rounded-2xl border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="intentarCerrar">Cancelar</button>
                <button type="submit" class="min-h-11 flex-1 rounded-2xl bg-cargo-bg text-sm font-semibold text-cargo-text disabled:opacity-60" :disabled="cargoForm.processing">Guardar compra</button>
            </div>
        </form>
        </div>

        <div v-if="formMode === 'abono'" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4" @click.self="intentarCerrar">
        <form class="mx-auto grid k-modal-card w-full max-w-lg grid-cols-1 gap-3 overflow-y-auto rounded-card bg-white p-4 shadow-card-lg md:grid-cols-2" enctype="multipart/form-data" @submit.prevent="submitAbono">
            <div class="flex items-center justify-between md:col-span-2">
                <h2 class="font-medium text-kredix-negro">Nuevo abono</h2>
                <button type="button" aria-label="Cerrar" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="intentarCerrar">
                    <X :size="18" />
                </button>
            </div>

            <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro md:col-span-2">
                <input v-model="esAjuste" type="checkbox" class="h-4 w-4" />
                Es ajuste / devolucion (no cuenta como dinero cobrado)
            </label>
            <p class="-mt-1 text-xs text-kredix-gris md:col-span-2">
                No marcar esta casilla si el intercambio salda una deuda del cliente (ej. recibimos un producto/servicio a cambio) — usar solo cuando el cliente devuelve un producto que ya se le vendio.
            </p>

            <div v-if="!esAjuste && planesConCuotasPendientes.length === 1" class="flex flex-col gap-1 rounded-lg bg-gray-50 p-3 md:col-span-2">
                <p class="text-sm font-medium text-kredix-negro">Este abono se aplica al plan de financiamiento activo</p>
                <p class="text-xs text-kredix-gris">{{ planesConCuotasPendientes[0].descripcion }} — el monto se reparte automaticamente entre las cuotas pendientes (llenar y desbordar). Mientras el plan tenga saldo, ningun abono puede quedar fuera de el.</p>
            </div>

            <div v-else-if="!esAjuste && planesConCuotasPendientes.length > 1" class="flex flex-col gap-1 md:col-span-2">
                <label class="text-sm font-medium text-kredix-negro">Aplicar a plan de financiamiento</label>
                <select v-model="abonoForm.plan_financiamiento_id" required class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                    <option v-for="p in planesConCuotasPendientes" :key="p.id" :value="p.id">{{ p.descripcion }} — {{ formatMoney(p.monto_total) }}</option>
                </select>
                <p class="text-xs text-kredix-gris">El monto se reparte automaticamente entre las cuotas pendientes del plan elegido (llenar y desbordar). Mientras un plan tenga saldo, ningun abono puede quedar fuera de el.</p>
            </div>
            <p v-if="abonoForm.errors.plan_financiamiento_id" class="text-sm text-kredix-rojo md:col-span-2">{{ abonoForm.errors.plan_financiamiento_id }}</p>

            <!-- adenda v2: el comprobante va primero; si se sube, la lectura llena lo de abajo. Sin el, el modal es el de siempre -->
            <div class="flex flex-col gap-1 rounded-lg border border-dashed border-sky-300 bg-sky-50/50 p-2 md:col-span-2" data-comprobante-arriba>
                <label class="text-sm font-medium text-kredix-negro">Comprobante <span class="font-normal text-kredix-gris">(opcional; en efectivo no hace falta)</span></label>
                <p class="text-xs text-kredix-gris">Sube la captura o el PDF y lo leemos por ti.</p>
                <FotoInput :archivo="abonoForm.comprobante" accept="image/*,application/pdf" @elegidos="onFileChange" @quitar="quitarComprobante" />
                <p v-if="leyendoComprobante" class="flex items-center gap-2 text-sm text-kredix-gris" role="status">
                    <span class="h-3.5 w-3.5 animate-spin rounded-full border-2 border-gray-300 border-t-kredix-rojo"></span>
                    Leyendo comprobante… puedes seguir llenando el formulario
                </p>
                <p v-else-if="lecturaIa" class="text-xs text-sky-800">Datos leídos del comprobante: revisa los marcados «leído» antes de guardar.</p>
                <p v-if="avisoLectura" class="rounded-lg bg-amber-50 px-2 py-1 text-xs text-amber-900">{{ avisoLectura }}</p>
                <p v-if="comprobanteHeicError" class="text-sm text-kredix-rojo">{{ comprobanteHeicError }}</p>
                <p v-if="abonoForm.errors.comprobante" class="text-sm text-kredix-rojo">{{ abonoForm.errors.comprobante }}</p>
            </div>

            <div class="flex flex-col gap-1">
                <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro">Fecha <span v-if="esLeido('fecha')" class="rounded bg-sky-100 px-1.5 text-xs font-medium text-sky-800">leído</span></label>
                <input v-model="abonoForm.fecha" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
            </div>

            <div class="flex flex-col gap-1">
                <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro">Monto <span v-if="esLeido('monto')" class="rounded bg-sky-100 px-1.5 text-xs font-medium text-sky-800">leído</span></label>
                <p v-if="montoBsLeido" class="rounded-lg bg-amber-50 px-2 py-1 text-xs text-amber-900">
                    Leído en el comprobante: <span class="font-semibold">{{ montoBsLeido.monto_bs ? formatBs(montoBsLeido.monto_bs) : montoBsLeido.monto + ' (moneda no identificada)' }}</span> — escribe el equivalente en $
                </p>
                <input v-model="abonoForm.monto" type="number" step="0.01" min="0" :class="['min-h-11 rounded-lg border px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none', revisarMonto ? 'border-amber-400 bg-amber-50 ring-2 ring-amber-300' : 'border-gray-300']" />
                <p v-if="abonoForm.errors.monto" class="text-sm text-kredix-rojo">{{ abonoForm.errors.monto }}</p>
            </div>

            <div class="flex flex-col gap-1 md:col-span-2">
                <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro">Metodo de pago <span v-if="esLeido('metodo_pago')" class="rounded bg-sky-100 px-1.5 text-xs font-medium text-sky-800">leído</span></label>
                <select v-model="abonoForm.metodo_pago" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                    <option value="efectivo">Efectivo</option>
                    <option value="zelle">Zelle</option>
                    <option value="binance">Binance</option>
                    <option value="transferencia">Transferencia</option>
                    <option value="pago_movil">Pago Movil</option>
                    <option value="bancamiga_divisa">Bancamiga Divisa</option>
                    <option value="punto_venta">Punto de Venta</option>
                    <option value="intercambio">Intercambio</option>
                    <option value="devolucion">Devolucion</option>
                </select>
            </div>

            <div v-if="abonoForm.metodo_pago !== 'efectivo'" class="flex flex-col gap-1 md:col-span-2">
                <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro">Referencia <span v-if="esLeido('referencia')" class="rounded bg-sky-100 px-1.5 text-xs font-medium text-sky-800">leído</span></label>
                <input v-model="abonoForm.referencia" type="text" :placeholder="placeholderReferencia(abonoForm.metodo_pago)" :class="['min-h-11 rounded-lg border px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none', revisarReferencia ? 'border-amber-400 bg-amber-50 ring-2 ring-amber-300' : 'border-gray-300']" />
                <p v-if="revisarReferencia" class="text-xs text-amber-900">No se leyó una referencia completa: escríbela desde el comprobante.</p>
                <p v-if="abonoForm.errors.referencia" class="text-sm text-kredix-rojo">{{ abonoForm.errors.referencia }}</p>
            </div>

            <div class="flex flex-col gap-1 md:col-span-2">
                <label class="flex items-center gap-2 text-sm font-medium text-kredix-negro">Comentario <span v-if="esLeido('comentario')" class="rounded bg-sky-100 px-1.5 text-xs font-medium text-sky-800">leído</span></label>
                <textarea v-model="abonoForm.comentario" rows="2" class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                <p v-if="abonoForm.errors.comentario" class="text-sm text-kredix-rojo">{{ abonoForm.errors.comentario }}</p>
            </div>

            <div class="k-modal-pie mt-1 flex gap-2 md:col-span-2">
                <button type="button" class="min-h-11 flex-1 rounded-2xl border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="intentarCerrar">Cancelar</button>
                <button type="submit" class="min-h-11 flex-1 rounded-2xl bg-abono-bg text-sm font-semibold text-abono-text disabled:opacity-60" :disabled="abonoForm.processing || verificandoDuplicado">{{ verificandoDuplicado ? 'Verificando...' : 'Guardar abono' }}</button>
            </div>
        </form>
        </div>

        <div v-if="formMode === 'gestion'" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4" @click.self="intentarCerrar">
        <form class="mx-auto flex k-modal-card w-full max-w-md flex-col gap-3 overflow-y-auto rounded-card bg-white p-4 shadow-card-lg" @submit.prevent="submitGestion">
            <div class="flex items-center justify-between">
                <h2 class="font-medium text-kredix-negro">Anotar gestión</h2>
                <button type="button" aria-label="Cerrar" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="intentarCerrar">
                    <X :size="18" />
                </button>
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Fecha</label>
                <input v-model="gestionForm.fecha" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Tipo de contacto</label>
                <select v-model="gestionForm.tipo_contacto" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                    <option value="llamada">Llamada</option>
                    <option value="whatsapp">WhatsApp</option>
                    <option value="visita">Visita</option>
                    <option value="otro">Otro</option>
                </select>
                <p v-if="gestionForm.errors.tipo_contacto" class="text-sm text-kredix-rojo">{{ gestionForm.errors.tipo_contacto }}</p>
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Comentario</label>
                <textarea v-model="gestionForm.comentario" rows="2" placeholder="ej: cliente indico que paga la proxima semana" class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                <p v-if="gestionForm.errors.comentario" class="text-sm text-kredix-rojo">{{ gestionForm.errors.comentario }}</p>
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Fecha prometida <span class="font-normal text-kredix-gris">(opcional)</span></label>
                <input v-model="gestionForm.fecha_prometida" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                <p v-if="gestionForm.errors.fecha_prometida" class="text-sm text-kredix-rojo">{{ gestionForm.errors.fecha_prometida }}</p>
            </div>

            <div class="k-modal-pie mt-1 flex gap-2">
                <button type="button" class="min-h-11 flex-1 rounded-2xl border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="intentarCerrar">Cancelar</button>
                <button type="submit" class="min-h-11 flex-1 rounded-2xl bg-kredix-negro text-sm font-semibold text-white disabled:opacity-60" :disabled="gestionForm.processing">Guardar</button>
            </div>
        </form>
        </div>

        <div v-if="formMode === 'editar'" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4" @click.self="intentarCerrar">
        <form class="mx-auto flex k-modal-card w-full max-w-md flex-col gap-3 overflow-y-auto rounded-card bg-white p-4 shadow-card-lg" @submit.prevent="submitEditMov">
            <div class="flex items-center justify-between">
                <h2 class="font-medium text-kredix-negro">Editando {{ editTipo === 'cargo' ? 'compra' : (editTipo === 'gestion' ? 'gestión' : 'abono/ajuste') }}</h2>
                <button type="button" aria-label="Cerrar" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris active:bg-gray-100" @click="intentarCerrar">
                    <X :size="18" />
                </button>
            </div>

            <div v-if="editTipo !== 'gestion'" class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Descripcion</label>
                <input v-model="editForm.descripcion" type="text" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                <p v-if="editForm.errors.descripcion" class="text-sm text-kredix-rojo">{{ editForm.errors.descripcion }}</p>
            </div>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Fecha</label>
                <input v-model="editForm.fecha" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
            </div>

            <template v-if="editTipo === 'gestion'">
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Tipo de contacto</label>
                    <select v-model="editForm.tipo_contacto" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option value="llamada">Llamada</option>
                        <option value="whatsapp">WhatsApp</option>
                        <option value="visita">Visita</option>
                        <option value="otro">Otro</option>
                    </select>
                    <p v-if="editForm.errors.tipo_contacto" class="text-sm text-kredix-rojo">{{ editForm.errors.tipo_contacto }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Comentario</label>
                    <textarea v-model="editForm.comentario" rows="2" class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                    <p v-if="editForm.errors.comentario" class="text-sm text-kredix-rojo">{{ editForm.errors.comentario }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Fecha prometida <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <input v-model="editForm.fecha_prometida" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editForm.errors.fecha_prometida" class="text-sm text-kredix-rojo">{{ editForm.errors.fecha_prometida }}</p>
                </div>
            </template>

            <template v-else-if="editTipo === 'cargo'">
                <div class="flex gap-2">
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Cantidad</label>
                        <input v-model="editForm.cantidad" type="number" step="0.01" min="0" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                        <p v-if="editForm.errors.cantidad" class="text-sm text-kredix-rojo">{{ editForm.errors.cantidad }}</p>
                    </div>
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Precio unit.</label>
                        <input v-model="editForm.precio_unitario" type="number" step="0.01" min="0" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                        <p v-if="editForm.errors.precio_unitario" class="text-sm text-kredix-rojo">{{ editForm.errors.precio_unitario }}</p>
                    </div>
                </div>
                <div class="flex gap-2">
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Plazo (meses)</label>
                        <input v-model="editForm.plazo_meses" type="number" min="1" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                        <p v-if="editForm.errors.plazo_meses" class="text-sm text-kredix-rojo">{{ editForm.errors.plazo_meses }}</p>
                    </div>
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <label class="text-sm font-medium text-kredix-negro">Frecuencia</label>
                        <select v-model="editForm.frecuencia_pago" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                            <option value="semanal">Semanal</option>
                            <option value="quincenal">Quincenal</option>
                            <option value="mensual">Mensual</option>
                        </select>
                    </div>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Modalidad de precio</label>
                    <div class="flex gap-4">
                        <label class="flex items-center gap-1 text-sm text-kredix-negro">
                            <input v-model="editForm.modalidad_precio" type="radio" value="divisa" class="h-4 w-4" />
                            Divisa
                        </label>
                        <label class="flex items-center gap-1 text-sm text-kredix-negro">
                            <input v-model="editForm.modalidad_precio" type="radio" value="bcv" class="h-4 w-4" />
                            BCV
                        </label>
                    </div>
                    <p v-if="faltaTasaBcvEdit" class="text-sm text-amber-600">Falta tasa BCV para este registro</p>
                </div>
                <label class="flex min-h-11 items-center gap-3 text-sm text-kredix-negro">
                    <input v-model="editForm.pendiente_entrega" type="checkbox" class="h-6 w-6 shrink-0" />
                    Aún no entregado (apartado)
                </label>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Comentario <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <textarea v-model="editForm.comentario" rows="2" class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                    <p v-if="editForm.errors.comentario" class="text-sm text-kredix-rojo">{{ editForm.errors.comentario }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Foto del producto <span class="font-normal text-kredix-gris">(opcional, reemplaza la actual)</span></label>
                    <FotoInput :archivo="editForm.foto_producto" @elegidos="onEditFotoProductoChange" @quitar="editForm.foto_producto = null" />
                    <p v-if="editFotoProductoHeicError" class="text-sm text-kredix-rojo">{{ editFotoProductoHeicError }}</p>
                    <p v-if="editForm.errors.foto_producto" class="text-sm text-kredix-rojo">{{ editForm.errors.foto_producto }}</p>
                </div>
            </template>

            <template v-else>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Monto</label>
                    <input v-model="editForm.monto" type="number" step="0.01" min="0" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editForm.errors.monto" class="text-sm text-kredix-rojo">{{ editForm.errors.monto }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Metodo de pago</label>
                    <select v-model="editForm.metodo_pago" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option value="" disabled>Selecciona...</option>
                        <option value="efectivo">Efectivo</option>
                        <option value="zelle">Zelle</option>
                        <option value="binance">Binance</option>
                        <option value="transferencia">Transferencia</option>
                        <option value="pago_movil">Pago Movil</option>
                        <option value="bancamiga_divisa">Bancamiga Divisa</option>
                        <option value="punto_venta">Punto de Venta</option>
                        <option value="intercambio">Intercambio</option>
                        <option value="devolucion">Devolucion</option>
                    </select>
                </div>
                <div v-if="editForm.metodo_pago !== 'efectivo'" class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Referencia</label>
                    <input v-model="editForm.referencia" type="text" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editForm.errors.referencia" class="text-sm text-kredix-rojo">{{ editForm.errors.referencia }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Comentario</label>
                    <textarea v-model="editForm.comentario" rows="2" class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                    <p v-if="editForm.errors.comentario" class="text-sm text-kredix-rojo">{{ editForm.errors.comentario }}</p>
                </div>
                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Foto de comprobante <span class="font-normal text-kredix-gris">(opcional, reemplaza la actual)</span></label>
                    <button v-if="editComprobanteUrlActual" type="button" class="flex w-fit items-center gap-1.5 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-kredix-negro" @click="fotoModalUrls = [editComprobanteUrlActual]; fotoModalIndice = 0">
                        <img v-if="!imgErrores[`ec${editingMovId}`]" :src="editComprobanteThumbUrlActual" alt="comprobante actual" class="h-10 w-10 rounded object-cover" @error="onImgError(`ec${editingMovId}`)" />
                        <ImageOff v-else :size="18" class="text-kredix-gris" />
                        Comprobante actual
                    </button>
                    <FotoInput :archivo="editForm.comprobante" @elegidos="onEditComprobanteChange" @quitar="editForm.comprobante = null" />
                    <p v-if="editComprobanteHeicError" class="text-sm text-kredix-rojo">{{ editComprobanteHeicError }}</p>
                    <p v-if="editForm.errors.comprobante" class="text-sm text-kredix-rojo">{{ editForm.errors.comprobante }}</p>
                </div>
                <div v-if="editEstadoValidacion" class="flex items-center justify-between rounded-lg border border-gray-200 px-3 py-2">
                    <span class="flex items-center gap-2 text-sm font-medium text-kredix-negro">
                        <span class="h-2 w-2 rounded-full" :class="dotValidacion(editEstadoValidacion)"></span>
                        {{ editEstadoValidacion === 'validado' ? 'Validado' : 'Pendiente por validar' }}
                    </span>
                    <button
                        type="button"
                        role="switch"
                        :aria-checked="editEstadoValidacion === 'validado'"
                        class="min-h-8 rounded-full px-3 text-xs font-semibold text-white"
                        :class="editEstadoValidacion === 'validado' ? 'bg-green-600' : 'bg-amber-500'"
                        @click="toggleValidacion"
                    >
                        Marcar {{ editEstadoValidacion === 'validado' ? 'pendiente' : 'validado' }}
                    </button>
                </div>
            </template>

            <div v-if="editTipo !== 'gestion'" class="flex gap-2">
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Moneda</label>
                    <select v-model="editForm.moneda" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                        <option value="usd">USD</option>
                        <option value="ves">VES</option>
                    </select>
                </div>
                <div class="flex min-w-0 flex-1 flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Tasa cambio <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <input v-model="editForm.tasa_cambio" type="number" step="0.0001" min="0" class="min-h-11 w-full min-w-0 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                </div>
            </div>
            <p v-if="editTipo !== 'gestion' && editForm.errors.tasa_cambio" class="text-sm text-kredix-rojo">{{ editForm.errors.tasa_cambio }}</p>

            <div class="flex flex-col gap-1">
                <label class="text-sm font-medium text-kredix-negro">Motivo de edicion</label>
                <textarea v-model="editForm.motivo_edicion" rows="2" placeholder="ej: se corrigio el monto, el cliente pago de mas" class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                <p v-if="editForm.errors.motivo_edicion" class="text-sm text-kredix-rojo">{{ editForm.errors.motivo_edicion }}</p>
            </div>

            <div class="k-modal-pie mt-1 flex gap-2">
                <button type="button" class="min-h-11 flex-1 rounded-2xl border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="intentarCerrar">Cancelar</button>
                <button
                    type="submit"
                    class="min-h-11 flex-1 rounded-2xl text-sm font-semibold disabled:opacity-60"
                    :class="editTipo === 'cargo' ? 'bg-cargo-bg text-cargo-text' : (editTipo === 'gestion' ? 'bg-kredix-negro text-white' : 'bg-abono-bg text-abono-text')"
                    :disabled="editForm.processing"
                >
                    Guardar cambios
                </button>
            </div>
        </form>
        </div>

        <div v-if="mostrarConfirmarDescarte" class="fixed inset-0 z-40 flex items-center justify-center bg-black/40 px-4" @click.self="cancelarDescarte">
            <div class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">Tienes cambios sin guardar</p>
                <p class="mt-1 text-sm text-kredix-gris">¿Deseas salir sin guardar?</p>
                <div class="mt-4 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarDescarte">Cancelar</button>
                    <button type="button" class="min-h-11 flex-1 rounded-lg bg-kredix-rojo text-sm font-semibold text-white active:opacity-80" @click="confirmarDescarte">Salir sin guardar</button>
                </div>
            </div>
        </div>

        <div v-if="modalDuplicadoAbierto" class="fixed inset-0 z-40 flex items-center justify-center bg-black/40 px-4" @click.self="cancelarDuplicado">
            <div class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">Posible abono duplicado</p>
                <p v-if="duplicadoInfo" class="mt-1 text-sm text-kredix-gris">
                    Ya existe un abono de <span class="font-medium text-kredix-negro">{{ formatMoney(duplicadoInfo?.monto) }}</span> registrado
                    {{ duplicadoInfo?.fecha_hoy ? 'hoy' : 'hace poco' }} a las {{ duplicadoInfo?.hora }} por {{ duplicadoInfo?.usuario }}.
                </p>
                <p v-if="referenciaDuplicadaInfo" class="mt-1 rounded-lg bg-amber-50 p-2 text-sm text-amber-900">
                    <template v-if="referenciaDuplicadaInfo.coincidencia === 'exacta'">Esta referencia ya se usó</template>
                    <template v-else>Posible: esta referencia coincide con la terminación de la usada</template>
                    en el abono #{{ referenciaDuplicadaInfo.movimiento_id }} de
                    <span class="font-medium">{{ referenciaDuplicadaInfo.cliente }}</span> del {{ referenciaDuplicadaInfo.fecha }}
                    ({{ formatMoney(referenciaDuplicadaInfo.monto) }}, ref. {{ referenciaDuplicadaInfo.referencia }}).
                </p>
                <p class="mt-1 text-sm text-kredix-gris">Confirma que este es un abono distinto antes de continuar.</p>
                <div class="mt-4 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarDuplicado">Cancelar</button>
                    <button type="button" class="min-h-11 flex-1 rounded-lg bg-abono-bg text-sm font-semibold text-abono-text active:opacity-80" @click="confirmarDuplicadoYEnviar">Confirmar, es un abono distinto</button>
                </div>
            </div>
        </div>

        <p v-if="movimientos.length === 0" class="text-sm text-kredix-gris">Todavia no hay movimientos registrados.</p>

        <div v-if="movimientos.length > 0" class="relative">
            <Search :size="16" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-kredix-gris" />
            <input
                v-model="busquedaMovimientos"
                type="text"
                placeholder="Buscar por descripcion o fecha..."
                class="min-h-11 w-full rounded-lg border border-gray-300 pl-9 pr-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
            />
        </div>

        <p v-if="movimientos.length > 0 && movimientosFiltrados.length === 0" class="text-sm text-kredix-gris">Sin resultados para "{{ busquedaMovimientos }}".</p>

        <div v-if="movimientosFiltrados.length > 0" class="flex flex-col gap-2 md:hidden">
            <div
                v-for="(m, idx) in movimientosFiltrados"
                :key="m.id"
                class="rounded-xl border border-[#e3e8ee] p-3 shadow-[0_1px_3px_rgba(0,55,112,0.08)]"
                :class="idx % 2 === 1 ? 'bg-gray-50' : 'bg-white'"
            >
                <button type="button" class="flex w-full items-start justify-between gap-3 text-left" @click="toggleDetalle(m.id)">
                    <div class="flex min-w-0 flex-col gap-0.5">
                        <div class="flex items-center gap-2">
                            <span class="text-xs text-kredix-gris">{{ formatFecha(m.fecha) }}</span>
                            <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="badgeTipo(m.tipo)">{{ etiquetaTipo(m.tipo) }}</span>
                        </div>
                        <p class="break-words text-sm text-kredix-negro">
                            <template v-if="m.tipo === 'gestion'">{{ tipoContactoLabel[m.tipo_contacto] ?? m.tipo_contacto }} — {{ m.comentario }}</template>
                            <template v-else>{{ m.descripcion }}</template>
                        </p>
                    </div>
                    <div class="flex shrink-0 flex-col items-end gap-0.5">
                        <span v-if="m.tipo === 'gestion'" class="tabular-nums text-sm font-semibold text-kredix-negro">-</span>
                        <span v-else class="tabular-nums inline-flex items-center gap-0.5 text-sm font-semibold" :class="estiloMovimiento(m.tipo).color">
                            <component :is="estiloMovimiento(m.tipo).icono" :size="12" />
                            {{ estiloMovimiento(m.tipo).signo }}{{ formatMoney(m.tipo === 'cargo' ? m.precio_unitario : m.monto) }}
                        </span>
                        <span v-if="m.tipo === 'cargo' && m.modalidad_precio === 'bcv'" class="text-xs font-medium text-amber-600">BCV</span>
                        <span v-if="m.es_contado" class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700">Contado</span>
                        <span v-if="m.pendiente_entrega" class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700">Pendiente de entrega</span>
                        <span v-if="m.origen === 'activopos'" data-insignia-activopos class="rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800">Desde ActivoPOS{{ m.ticket_externo ? ` · Ticket ${m.ticket_externo}` : '' }}</span>
                        <span class="tabular-nums text-xs text-kredix-gris">saldo {{ formatMoney(m.saldoAcumulado) }}</span>
                    </div>
                </button>

                <div v-if="detalleAbierto === m.id" class="mt-2 flex flex-col gap-1.5 border-t border-gray-100 pt-2 text-xs">
                    <div class="flex justify-between">
                        <span class="text-kredix-gris">Cantidad</span>
                        <span class="text-kredix-negro">{{ m.tipo === 'gestion' ? '-' : (m.cantidad ?? '-') }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-kredix-gris">Metodo</span>
                        <span class="text-kredix-negro">
                            {{ m.tipo === 'gestion' ? '-' : (m.metodo_pago ? etiquetaMetodoPago(m.metodo_pago) : '-') }}{{ m.referencia ? ` · ${m.referencia}` : '' }}
                        </span>
                    </div>
                    <div v-if="estadoValidacionEfectivo(m)" class="flex items-center justify-between">
                        <span class="text-kredix-gris">Estado</span>
                        <span class="inline-flex items-center gap-1.5 text-kredix-negro">
                            {{ estadoValidacionEfectivo(m) === 'validado' ? 'Validado' : 'Pendiente' }}
                            <EstadoValidacionLed :movimiento-id="m.id" :estado="estadoValidacionEfectivo(m)" />
                        </span>
                    </div>
                    <div v-if="m.registrado_por" class="flex justify-between">
                        <span class="text-kredix-gris">Registrado por</span>
                        <span class="text-kredix-gris">{{ m.registrado_por }}</span>
                    </div>
                    <p v-if="m.tipo === 'cargo' && m.plazo_meses" class="text-kredix-gris">{{ textoPlazo(m.plazo_meses, m.frecuencia_pago) }}</p>
                    <div v-if="m.seriales?.length" class="flex flex-col gap-1" data-seriales>
                        <span class="text-kredix-gris">Seriales (garantía)</span>
                        <div v-for="s in m.seriales" :key="s.id" class="flex items-center gap-2">
                            <template v-if="serialEditando?.id === s.id">
                                <input v-model="serialEditando.valor" type="text" autocapitalize="characters" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-3 text-base uppercase text-kredix-negro" @click.stop />
                                <button type="button" class="min-h-11 rounded-lg bg-kredix-negro px-3 text-sm font-medium text-white" @click.stop="guardarSerial">Guardar</button>
                                <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm text-kredix-negro" @click.stop="serialEditando = null">Cancelar</button>
                            </template>
                            <template v-else>
                                <span class="min-w-0 flex-1 break-all font-mono text-sm text-kredix-negro">{{ s.serial }}</span>
                                <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm text-kredix-negro active:bg-gray-100" aria-label="Corregir serial" @click.stop="editarSerial(s)">Corregir</button>
                            </template>
                        </div>
                        <p v-if="serialEditando && errorSerial" class="text-sm text-kredix-rojo">{{ errorSerial }}</p>
                    </div>
                    <SerialesAgregar :movimiento="m" :lector-ia="lectorIa" />
                    <p v-if="(m.tipo === 'abono' || m.tipo === 'ajuste_devolucion' || m.tipo === 'cargo') && esComentarioVisible(m.comentario)" class="text-kredix-gris">{{ m.comentario }}</p>
                    <div v-if="m.comprobante_url || m.producto_url" class="flex gap-3">
                        <button v-if="m.comprobante_url" type="button" class="flex items-center gap-1 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-kredix-negro" @click.stop="abrirFotoMovimiento(m, 'comprobante')">
                            <FileText v-if="m.comprobante_es_pdf" :size="18" class="text-kredix-rojo" />
                            <img v-else-if="!imgErrores[`mc${m.id}`]" :src="m.comprobante_thumb_url" alt="comprobante" class="h-8 w-8 rounded object-cover" @error="onImgError(`mc${m.id}`)" />
                            <ImageOff v-else :size="18" class="text-kredix-gris" />
                            {{ m.comprobante_es_pdf ? 'comprobante PDF' : 'comprobante' }}
                        </button>
                        <button v-if="m.producto_url" type="button" class="flex items-center gap-1 rounded-lg border border-gray-300 px-2 py-1.5 text-sm text-kredix-negro" @click.stop="abrirFotoMovimiento(m, 'producto')">
                            <img v-if="!imgErrores[`mp${m.id}`]" :src="m.producto_thumb_url" alt="foto producto" class="h-8 w-8 rounded object-cover" @error="onImgError(`mp${m.id}`)" />
                            <ImageOff v-else :size="18" class="text-kredix-gris" />
                            foto producto
                        </button>
                    </div>
                    <div v-if="m.editado" class="flex flex-col gap-0.5">
                        <span class="w-fit rounded-full bg-amber-100 px-2 py-0.5 font-medium text-amber-700">editado</span>
                        <span class="text-kredix-gris">{{ m.motivo_edicion }}</span>
                    </div>
                    <div class="mt-1 flex w-fit gap-2 self-start">
                        <button type="button" class="min-h-9 rounded-lg border border-gray-300 px-2 text-sm font-medium text-kredix-negro active:bg-gray-100" @click.stop="openEditMov(m)">
                            Editar
                        </button>
                        <button type="button" class="min-h-9 rounded-lg border border-kredix-rojo px-2 text-sm font-medium text-kredix-rojo active:bg-red-50" @click.stop="confirmarEliminarMov(m)">
                            Eliminar
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="movimientosFiltrados.length > 0" class="hidden rounded-xl border border-[#e3e8ee] bg-white shadow-[0_1px_3px_rgba(0,55,112,0.08)] md:block">
            <table class="w-full table-fixed text-left text-sm">
                <colgroup>
                    <col class="w-[92px]" />
                    <col class="w-[72px]" />
                    <col />
                    <col class="w-[44px]" />
                    <col class="w-[100px]" />
                    <col class="w-[100px]" />
                    <col class="w-[56px]" />
                    <col class="w-[84px]" />
                    <col class="w-[60px]" />
                </colgroup>
                <thead class="bg-gray-100 text-xs uppercase text-kredix-gris">
                    <tr>
                        <th class="px-2 py-2">Fecha</th>
                        <th class="px-2 py-2">Tipo</th>
                        <th class="px-2 py-2">Descripcion</th>
                        <th class="px-2 py-2 text-right">Cant.</th>
                        <th class="px-2 py-2 text-right">Precio/Monto</th>
                        <th class="px-2 py-2">Metodo</th>
                        <th class="px-2 py-2">Estado</th>
                        <th class="px-2 py-2 text-right">Saldo</th>
                        <th class="px-2 py-2"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(m, idx) in movimientosFiltrados"
                        :key="m.id"
                        class="border-t border-gray-100 align-top"
                        :class="[idx % 2 === 1 ? 'bg-gray-50' : 'bg-white', m.tipo === 'gestion' ? 'italic' : '']"
                    >
                        <td class="whitespace-nowrap px-2 py-2 text-kredix-negro">{{ formatFecha(m.fecha) }}</td>
                        <td class="px-2 py-2">
                            <span class="rounded-full px-2 py-0.5 text-xs font-medium not-italic" :class="badgeTipo(m.tipo)">{{ etiquetaTipo(m.tipo) }}</span>
                        </td>
                        <td class="break-words px-2 py-2 text-kredix-negro">
                            <template v-if="m.tipo === 'gestion'">
                                {{ tipoContactoLabel[m.tipo_contacto] ?? m.tipo_contacto }} — {{ m.comentario }}
                            </template>
                            <template v-else>
                                {{ m.descripcion }}
                                <span v-if="m.tipo === 'cargo' && m.plazo_meses" class="block text-xs text-kredix-gris">{{ textoPlazo(m.plazo_meses, m.frecuencia_pago) }}</span>
                                <span v-for="s in m.seriales" :key="s.id" class="mt-1 flex items-center gap-2 text-xs text-kredix-gris" data-serial-fila>
                                    <template v-if="serialEditando?.id === s.id">
                                        <input v-model="serialEditando.valor" type="text" autocapitalize="characters" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-2 text-sm uppercase text-kredix-negro" @click.stop />
                                        <button type="button" class="min-h-11 rounded-lg bg-kredix-negro px-3 text-sm font-medium text-white" @click.stop="guardarSerial">Guardar</button>
                                        <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm text-kredix-negro" @click.stop="serialEditando = null">Cancelar</button>
                                    </template>
                                    <template v-else>
                                        <span class="font-mono text-kredix-negro">S/N {{ s.serial }}</span>
                                        <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm text-kredix-negro active:bg-gray-100" aria-label="Corregir serial" @click.stop="editarSerial(s)">Corregir</button>
                                    </template>
                                </span>
                                <span v-if="serialEditando && errorSerial && m.seriales?.some((s) => s.id === serialEditando.id)" class="block text-xs text-kredix-rojo">{{ errorSerial }}</span>
                                <SerialesAgregar :movimiento="m" :lector-ia="lectorIa" class="mt-1" />
                                <span v-if="m.origen === 'activopos'" data-insignia-activopos class="mt-1 block w-fit max-w-full rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800">Desde ActivoPOS{{ m.ticket_externo ? ` · Ticket ${m.ticket_externo}` : '' }}</span>
                                <span v-if="(m.tipo === 'abono' || m.tipo === 'ajuste_devolucion' || m.tipo === 'cargo') && esComentarioVisible(m.comentario)" class="block text-xs text-kredix-gris">{{ m.comentario }}</span>
                                <button v-if="m.comprobante_url" type="button" class="mt-1 flex items-center gap-1 rounded-lg border border-gray-300 px-2 py-1 text-sm text-kredix-negro" @click.stop="abrirFotoMovimiento(m, 'comprobante')">
                                    <FileText v-if="m.comprobante_es_pdf" :size="16" class="text-kredix-rojo" />
                                    <img v-else-if="!imgErrores[`dc${m.id}`]" :src="m.comprobante_thumb_url" alt="comprobante" class="h-8 w-8 rounded object-cover" @error="onImgError(`dc${m.id}`)" />
                                    <ImageOff v-else :size="16" class="text-kredix-gris" />
                                    {{ m.comprobante_es_pdf ? 'comprobante PDF' : 'comprobante' }}
                                </button>
                                <button v-if="m.producto_url" type="button" class="mt-1 flex items-center gap-1 rounded-lg border border-gray-300 px-2 py-1 text-sm text-kredix-negro" @click.stop="abrirFotoMovimiento(m, 'producto')">
                                    <img v-if="!imgErrores[`dp${m.id}`]" :src="m.producto_thumb_url" alt="foto producto" class="h-8 w-8 rounded object-cover" @error="onImgError(`dp${m.id}`)" />
                                    <ImageOff v-else :size="16" class="text-kredix-gris" />
                                    foto producto
                                </button>
                            </template>
                            <button
                                v-if="m.editado"
                                type="button"
                                :title="m.motivo_edicion"
                                class="mt-1 block rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700 not-italic"
                                @click="toggleMotivo(m.id)"
                            >
                                editado
                            </button>
                            <p v-if="motivoAbierto === m.id" class="mt-1 text-xs text-kredix-gris">Motivo: {{ m.motivo_edicion }}</p>
                        </td>
                        <td class="break-words px-2 py-2 text-right text-kredix-negro">{{ m.tipo === 'gestion' ? '-' : (m.cantidad ?? '-') }}</td>
                        <td class="tabular-nums whitespace-nowrap px-2 py-2 text-right" :class="m.tipo === 'gestion' ? 'text-kredix-negro' : estiloMovimiento(m.tipo).color">
                            <span v-if="m.tipo === 'gestion'">-</span>
                            <span v-else class="inline-flex items-center gap-0.5">
                                <component :is="estiloMovimiento(m.tipo).icono" :size="12" />
                                {{ estiloMovimiento(m.tipo).signo }}{{ formatMoney(m.tipo === 'cargo' ? m.precio_unitario : m.monto) }}
                            </span>
                            <span v-if="m.tipo === 'cargo' && m.modalidad_precio === 'bcv'" class="block text-xs font-normal text-amber-600">BCV</span>
                            <span v-if="m.es_contado" class="ml-auto mt-0.5 block w-fit max-w-full whitespace-normal rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700">Contado</span>
                            <span v-if="m.pendiente_entrega" class="ml-auto mt-0.5 block w-fit max-w-full whitespace-normal rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700">Pendiente de entrega</span>
                        </td>
                        <td class="break-words px-2 py-2 text-kredix-gris">
                            <span>{{ m.tipo === 'gestion' ? '-' : (m.metodo_pago ? etiquetaMetodoPago(m.metodo_pago) : '-') }}{{ m.referencia ? ` · ${m.referencia}` : '' }}</span>
                            <span v-if="m.registrado_por" class="block text-xs">{{ m.registrado_por }}</span>
                        </td>
                        <td class="px-2 py-2">
                            <EstadoValidacionLed
                                v-if="estadoValidacionEfectivo(m)"
                                :movimiento-id="m.id"
                                :estado="estadoValidacionEfectivo(m)"
                            />
                            <span v-else class="text-kredix-gris">-</span>
                        </td>
                        <td class="tabular-nums whitespace-nowrap px-2 py-2 text-right font-medium text-kredix-negro">{{ formatMoney(m.saldoAcumulado) }}</td>
                        <td class="px-1 py-2 text-right">
                            <div class="flex flex-col items-end gap-0.5">
                                <button type="button" class="min-h-9 rounded-lg border border-gray-300 px-2 text-sm font-medium text-kredix-negro not-italic active:bg-gray-100" @click="openEditMov(m)">Editar</button>
                                <button type="button" class="min-h-9 rounded-lg border border-kredix-rojo px-2 text-sm font-medium text-kredix-rojo not-italic active:bg-red-50" @click="confirmarEliminarMov(m)">Eliminar</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <ExpedienteDocumentos :cliente-id="cliente.id" :documentos="documentos" :tipos="tiposDocumento" :compras="comprasDelCliente" />

        <div v-if="editandoCliente" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4">
            <form
                class="flex k-modal-card w-full max-w-md flex-col gap-3 overflow-y-auto rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]"
                @submit.prevent="submitEditarCliente"
            >
                <h2 class="font-medium text-kredix-negro">Editar cliente</h2>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Nombre</label>
                    <input v-model="editClienteForm.nombre" type="text" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editClienteForm.errors.nombre" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.nombre }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Telefono</label>
                    <PhoneInput v-model="editClienteForm.telefono" />
                    <p v-if="editClienteForm.errors.telefono" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.telefono }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Email</label>
                    <input v-model="editClienteForm.email" type="email" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editClienteForm.errors.email" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.email }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Cedula</label>
                    <input v-model="editClienteForm.cedula" type="text" placeholder="Ej: 8390140, sin puntos" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editClienteForm.errors.cedula" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.cedula }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Direccion <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <textarea v-model="editClienteForm.direccion" rows="2" class="rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                    <p v-if="editClienteForm.errors.direccion" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.direccion }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Contacto alterno <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <input v-model="editClienteForm.contacto_alterno_nombre" type="text" placeholder="Nombre" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
                    <p v-if="editClienteForm.errors.contacto_alterno_nombre" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.contacto_alterno_nombre }}</p>
                    <PhoneInput v-model="editClienteForm.contacto_alterno_telefono" />
                    <p v-if="editClienteForm.errors.contacto_alterno_telefono" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.contacto_alterno_telefono }}</p>
                </div>

                <div class="flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Notas <span class="font-normal text-kredix-gris">(opcional)</span></label>
                    <textarea v-model="editClienteForm.notas" rows="2" class="rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"></textarea>
                    <p v-if="editClienteForm.errors.notas" class="text-sm text-kredix-rojo">{{ editClienteForm.errors.notas }}</p>
                </div>

                <div class="k-modal-pie mt-1 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarEditarCliente">Cancelar</button>
                    <button type="submit" class="min-h-11 flex-1 rounded-lg bg-kredix-negro text-sm font-semibold text-white disabled:opacity-60" :disabled="editClienteForm.processing">Guardar cambios</button>
                </div>
            </form>
        </div>

        <div v-if="eventosAbierto" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4">
            <div class="flex k-modal-card w-full max-w-md flex-col gap-3 overflow-y-auto rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <h2 class="font-medium text-kredix-negro">Buscar en Eventos</h2>

                <p v-if="eventosSinMatch" class="text-sm text-kredix-gris">Sin coincidencias.</p>

                <template v-else-if="prospectoEncontrado">
                    <p
                        class="rounded-lg px-3 py-2 text-sm"
                        :class="prospectoEncontrado.nivel === 'seguro' ? 'bg-green-50 text-green-800' : 'bg-amber-50 text-amber-800'"
                    >
                        <span class="font-semibold">{{ prospectoEncontrado.nivel === 'seguro' ? 'Seguro' : 'Posible' }}:</span>
                        {{ prospectoEncontrado.motivo }}<template v-if="prospectoEncontrado.nivel !== 'seguro'">. Verifica que sea la misma persona antes de fusionar.</template>
                    </p>
                    <p class="text-xs text-kredix-gris">{{ prospectoEncontrado.nombre }} · Lote: {{ prospectoEncontrado.lote }}</p>

                    <div v-for="campo in [
                        { key: 'nombre', label: 'Nombre', actual: cliente.nombre },
                        { key: 'ci', label: 'Cedula', actual: cliente.cedula },
                        { key: 'telefono', label: 'Telefono', actual: cliente.telefono },
                        { key: 'correo', label: 'Correo', actual: cliente.email },
                    ]" :key="campo.key" class="flex flex-col gap-1 border-t border-gray-100 pt-2">
                        <p class="text-sm font-medium text-kredix-negro">{{ campo.label }}</p>
                        <label class="flex items-center gap-2 text-sm text-kredix-gris">
                            <input type="radio" :name="`fusion-${campo.key}`" :checked="!seleccionFusion[campo.key]" @change="seleccionFusion[campo.key] = false" />
                            Mantener actual: {{ campo.actual || '—' }}
                        </label>
                        <label class="flex items-center gap-2 text-sm text-kredix-gris" :class="{ 'opacity-40': !prospectoEncontrado[campo.key] }">
                            <input
                                type="radio"
                                :name="`fusion-${campo.key}`"
                                :checked="seleccionFusion[campo.key]"
                                :disabled="!prospectoEncontrado[campo.key]"
                                @change="seleccionFusion[campo.key] = true"
                            />
                            Usar valor de Eventos: {{ prospectoEncontrado[campo.key] || '—' }}
                        </label>
                    </div>
                </template>

                <button
                    v-if="prospectoEncontrado"
                    type="button"
                    class="min-h-11 self-start rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-gris active:bg-gray-100"
                    @click="descartarMatch"
                >
                    No es el mismo cliente
                </button>

                <div class="k-modal-pie mt-1 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cerrarEventosModal">
                        {{ prospectoEncontrado ? 'Cancelar' : 'Cerrar' }}
                    </button>
                    <button v-if="prospectoEncontrado" type="button" class="min-h-11 flex-1 rounded-lg bg-kredix-negro text-sm font-semibold text-white" @click="confirmarFusion">
                        Confirmar
                    </button>
                </div>
            </div>
        </div>

        <div v-if="eliminandoCliente" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4">
            <div v-if="eliminarPaso === 1" class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">¿Eliminar a {{ cliente.nombre }}?</p>
                <p class="mt-1 text-sm text-kredix-gris">El cliente dejara de aparecer en el listado. No se borra fisicamente.</p>
                <div class="mt-4 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarEliminarCliente">
                        Cancelar
                    </button>
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="avanzarEliminarCliente">
                        Continuar
                    </button>
                </div>
            </div>
            <div v-else class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">Esta accion no se puede deshacer facilmente.</p>
                <p class="mt-1 text-sm text-kredix-gris">¿Confirmas la eliminacion de {{ cliente.nombre }}?</p>
                <div class="mt-4 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarEliminarCliente">
                        Cancelar
                    </button>
                    <button type="button" class="min-h-11 flex-1 rounded-lg bg-kredix-rojo text-sm font-semibold text-white active:opacity-80" @click="doEliminarCliente">
                        Eliminar
                    </button>
                </div>
            </div>
        </div>

        <div v-if="eliminandoMovId" class="fixed inset-0 z-30 flex items-center justify-center bg-black/40 px-4" @click.self="cancelarEliminarMov">
            <div v-if="eliminarMovPaso === 1" class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">¿Seguro que deseas ELIMINAR este movimiento?</p>
                <p class="mt-2 text-lg font-semibold text-kredix-negro">
                    {{ movimientoAEliminar?.descripcion }}
                    <span v-if="movimientoAEliminar?.monto"> — {{ formatMoney(movimientoAEliminar.monto) }}</span>
                </p>
                <p v-if="movimientoAEliminar?.tipo === 'cargo' && movimientoAEliminar?.es_contado" class="mt-2 text-sm font-medium text-amber-700">También se anulará el pago de contado de esta línea.</p>
                <p class="mt-2 text-sm text-kredix-gris">Esta accion requiere un administrador para revertirla.</p>
                <div class="mt-4 flex gap-2">
                    <button type="button" autofocus class="min-h-11 flex-1 rounded-lg bg-kredix-negro text-sm font-semibold text-white active:opacity-80" @click="cancelarEliminarMov">
                        Cancelar
                    </button>
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-kredix-rojo text-sm font-medium text-kredix-rojo active:bg-red-50" @click="avanzarEliminarMov">
                        Si, eliminar
                    </button>
                </div>
            </div>
            <div v-else class="w-full max-w-sm rounded-xl bg-white p-4 shadow-[0_8px_24px_rgba(0,55,112,0.08),0_2px_6px_rgba(0,55,112,0.04)]">
                <p class="font-medium text-kredix-negro">¿Eliminar este movimiento?</p>
                <p class="mt-1 text-sm text-kredix-gris">No se borra de la base de datos, solo deja de contar en el saldo y de aparecer en el estado de cuenta.</p>
                <div class="mt-3 flex flex-col gap-1">
                    <label class="text-sm font-medium text-kredix-negro">Motivo <span class="font-normal text-kredix-gris">(obligatorio)</span></label>
                    <textarea
                        v-model="motivoEliminacionMov"
                        rows="2"
                        placeholder="ej: producto cargado por error, nunca se entrego"
                        class="min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                    ></textarea>
                </div>
                <div class="mt-4 flex gap-2">
                    <button type="button" class="min-h-11 flex-1 rounded-lg border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelarEliminarMov">
                        Cancelar
                    </button>
                    <button
                        type="button"
                        class="min-h-11 flex-1 rounded-lg bg-kredix-rojo text-sm font-semibold text-white disabled:opacity-60"
                        :disabled="!motivoEliminacionMov.trim() || eliminandoMovProcesando"
                        @click="confirmarYEliminarMov"
                    >
                        Eliminar
                    </button>
                </div>
            </div>
        </div>

        <ComprobanteLightbox :fotos="fotoModalUrls" :indice-inicial="fotoModalIndice" @close="fotoModalUrls = []" />
    </div>
        <!-- salida de impresion de los datos de envio: oculta en pantalla -->
        <EtiquetaImpresion :bloques="bloquesEnvio" tamano="grande" impresion />
    </div>
</template>
