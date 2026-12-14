<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { ChevronDown, Crown, Printer, Wrench } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import EtiquetaCompromiso from '../../Components/EtiquetaCompromiso.vue';
import { formatFecha } from '../../lib/formatFecha';
import { formatMoney } from '../../lib/formatMoney';

defineOptions({ layout: AppLayout });

const props = defineProps({
    misTickets: { type: Array, default: null },
    // etiquetas de paquete y categoria desde config('taller') (fuente unica)
    etiquetas: { type: Object, required: true },
    tickets: { type: Object, required: true },
    estado: { type: String, default: null },
    rango: { type: String, default: null },
    tipoServicio: { type: String, default: null },
    // rango libre (YYYY-MM-DD), excluyente con los chips de periodo
    desde: { type: String, default: null },
    hasta: { type: String, default: null },
    errorFechas: { type: String, default: null },
    // filtro "Por cobrar": atendidos A CUENTA cuyo cliente aun debe
    porCobrar: { type: Boolean, default: false },
    // {atrasados, hoy, manana} de TODOS los tickets en proceso (no solo de esta pagina)
    contadoresCompromiso: { type: Object, required: true },
    gruposCompromiso: { type: Object, required: true },
});

const CONTADORES = [
    { clave: 'atrasados', etiqueta: 'Atrasados' },
    { clave: 'hoy', etiqueta: 'Vencen hoy' },
    { clave: 'manana', etiqueta: 'Mañana' },
];

// encabezado de grupo (Atrasados, Hoy, ...) sobre el primer ticket en proceso de cada grupo;
// los atendidos van despues, sin encabezado
const encabezadoDe = computed(() => {
    const mapa = {};
    let previo = null;
    for (const t of props.tickets.data) {
        if (t.estado !== 'en_proceso') continue;
        if (t.compromiso.grupo !== previo) {
            mapa[t.id] = props.gruposCompromiso[t.compromiso.grupo];
            previo = t.compromiso.grupo;
        }
    }

    return mapa;
});

// activo: color propio de cada estado (negro=neutral, naranja/verde=semaforo).
// rojo se reserva para mora/urgencia en el resto de Kredix, no aplica aqui
const FILTROS = [
    { valor: null, etiqueta: 'Todos', activo: 'border-kredix-negro bg-kredix-negro/10 text-kredix-negro' },
    { valor: 'en_proceso', etiqueta: 'En proceso', activo: 'border-orange-500 bg-orange-50 text-orange-700' },
    { valor: 'atendido', etiqueta: 'Atendido', activo: 'border-green-600 bg-green-50 text-green-700' },
];

const RANGOS = [
    { valor: null, etiqueta: 'Todos' },
    { valor: 'hoy', etiqueta: 'Hoy' },
    { valor: 'esta_semana', etiqueta: 'Esta semana' },
    { valor: 'este_mes', etiqueta: 'Este mes' },
];

const TIPOS_SERVICIO_FILTRO = [
    { valor: null, etiqueta: 'Todos' },
    { valor: 'vip', etiqueta: 'VIP' },
    { valor: 'normal', etiqueta: 'Normal' },
];

// mismo patron que Clientes/Index.vue: mezcla filtros actuales + cambios,
// resetea a pagina 1 salvo que el cambio sea justamente de pagina
function irA(cambios) {
    const params = {
        estado: props.estado || undefined,
        rango: props.rango || undefined,
        tipo_servicio: props.tipoServicio || undefined,
        desde: props.desde || undefined,
        hasta: props.hasta || undefined,
        por_cobrar: props.porCobrar ? 1 : undefined,
        page: 1,
        ...cambios,
    };
    Object.keys(params).forEach((k) => (params[k] === null || params[k] === undefined) && delete params[k]);

    router.get('/taller', params, { preserveState: true, preserveScroll: true, replace: true });
}

function filtrar(valor) {
    irA({ estado: valor });
}

function filtrarRango(valor) {
    rangoAbierto.value = false;
    irA({ rango: valor, desde: null, hasta: null });
}

const hayRangoLibre = computed(() => !!(props.desde || props.hasta));
const rangoAbierto = ref(hayRangoLibre.value);
const desdeLibre = ref(props.desde ?? '');
const hastaLibre = ref(props.hasta ?? '');
watch(() => [props.desde, props.hasta], ([d, h]) => {
    desdeLibre.value = d ?? '';
    hastaLibre.value = h ?? '';
});

const fechasCruzadas = computed(() => !!desdeLibre.value && !!hastaLibre.value && desdeLibre.value > hastaLibre.value);
const rangoAplicable = computed(() => !!(desdeLibre.value || hastaLibre.value) && !fechasCruzadas.value);

function aplicarRango() {
    if (rangoAplicable.value) {
        irA({ rango: null, desde: desdeLibre.value || null, hasta: hastaLibre.value || null });
    }
}

// "Mas filtros": solo los secundarios; la insignia cuenta los activos
const masAbierto = ref(false);
const secundariosActivos = computed(() => (props.tipoServicio ? 1 : 0));
const hayFiltros = computed(() => !!(props.estado || props.porCobrar || props.rango || props.tipoServicio) || hayRangoLibre.value);

function limpiarFiltros() {
    rangoAbierto.value = false;
    desdeLibre.value = '';
    hastaLibre.value = '';
    irA({ estado: null, por_cobrar: null, rango: null, desde: null, hasta: null, tipo_servicio: null });
}

function filtrarTipoServicio(valor) {
    irA({ tipo_servicio: valor });
}

function alternarPorCobrar() {
    irA({ por_cobrar: props.porCobrar ? null : 1 });
}

function irAPagina(pagina) {
    irA({ page: pagina });
}

// atendido A CUENTA con deuda = ambar; el resto de atendidos, verde
function colorEstado(estado, cobro = null) {
    if (cobro?.estado === 'por_cobrar') return 'bg-amber-500';
    return estado === 'atendido' ? 'bg-green-500' : 'bg-orange-500';
}

function labelEstado(estado) {
    return estado === 'atendido' ? 'Atendido' : 'En proceso';
}

const TIPO_SERVICIO_LABEL = props.etiquetas.paquetes;
const CLASE_CHIP = 'min-h-10 rounded-full border px-1.5 text-[13px] font-medium sm:px-3 sm:text-sm';
const CHIP_INACTIVO = 'border-gray-300 text-kredix-negro';
const CHIP_NEUTRO = 'border-kredix-negro bg-kredix-negro/10 text-kredix-negro';
</script>

<template>
    <Head title="Taller" />

    <div class="mx-auto flex max-w-3xl flex-col gap-4">
        <div class="flex items-center justify-between">
            <h1 class="flex items-center gap-2 text-xl font-semibold text-kredix-negro">
                <Wrench :size="20" />
                Taller
            </h1>
            <div class="flex items-center gap-2">
                <a
                    href="/taller/bitacora/imprimir"
                    target="_blank"
                    rel="noopener"
                    title="Imprimir bitacora"
                    class="flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-gray-300 text-kredix-negro active:bg-gray-100"
                >
                    <Printer :size="18" />
                </a>
                <Link href="/taller/nuevo" class="min-h-11 whitespace-nowrap rounded-lg bg-kredix-negro px-4 text-sm font-medium leading-[2.75rem] text-white active:opacity-80">
                    + Nuevo ticket
                </Link>
            </div>
        </div>

        <div class="grid grid-cols-3 gap-2">
            <div v-for="c in CONTADORES" :key="c.clave" class="k-card rounded-k14 bg-white px-2 py-1.5 text-center">
                <p class="text-xl font-extrabold tabular-nums" :class="c.clave === 'atrasados' && contadoresCompromiso[c.clave] > 0 ? 'text-peligro' : 'text-tinta'">{{ contadoresCompromiso[c.clave] }}</p>
                <p class="text-xs font-semibold text-suave">{{ c.etiqueta }}</p>
            </div>
        </div>

        <div v-if="misTickets" class="flex flex-col gap-2">
            <h2 class="text-lg font-semibold text-kredix-negro">Mis tickets en proceso</h2>
            <p v-if="misTickets.length === 0" class="text-sm text-kredix-gris">No tienes tickets en proceso.</p>
            <Link
                v-for="t in misTickets"
                :key="t.id"
                :href="`/taller/${t.id}/revision`"
                class="flex min-h-20 flex-col justify-center rounded-xl border-2 border-orange-500 bg-white p-4 shadow-card active:bg-orange-50"
            >
                <p class="text-xl font-bold text-kredix-negro">{{ t.cliente ?? 'Trabajo de la tienda' }}<span v-if="t.incluye_armado" class="ml-2 rounded bg-black px-1.5 py-0.5 align-middle text-xs font-bold text-white">+ ARMADO</span></p>
                <p class="text-base text-kredix-gris">
                    {{ t.bici_marca_modelo }}
                    <span v-if="t.tipo_servicio">· {{ TIPO_SERVICIO_LABEL[t.tipo_servicio] ?? t.tipo_servicio }}</span>
                    · #{{ t.id }}
                </p>
                <EtiquetaCompromiso :compromiso="t.compromiso" class="mt-1 self-start" />
            </Link>
        </div>

        <div class="flex flex-col gap-2">
            <div class="flex flex-wrap gap-1" role="group" aria-label="Estado">
                <button v-for="f in FILTROS" :key="f.etiqueta" type="button" :class="[CLASE_CHIP, estado === f.valor ? f.activo : CHIP_INACTIVO]" :aria-pressed="estado === f.valor" @click="filtrar(f.valor)">
                    {{ f.etiqueta }}
                </button>
                <button type="button" :class="[CLASE_CHIP, porCobrar ? 'border-amber-500 bg-amber-50 text-amber-800' : CHIP_INACTIVO]" :aria-pressed="porCobrar" data-filtro-por-cobrar @click="alternarPorCobrar">
                    Por cobrar
                </button>
            </div>

            <div class="flex flex-wrap gap-1" role="group" aria-label="Fecha de ingreso">
                <button v-for="r in RANGOS" :key="r.etiqueta" type="button" :class="[CLASE_CHIP, !hayRangoLibre && rango === r.valor ? CHIP_NEUTRO : CHIP_INACTIVO]" :aria-pressed="!hayRangoLibre && rango === r.valor" @click="filtrarRango(r.valor)">
                    {{ r.etiqueta }}
                </button>
                <button type="button" :class="[CLASE_CHIP, hayRangoLibre ? CHIP_NEUTRO : CHIP_INACTIVO]" :aria-pressed="hayRangoLibre" :aria-expanded="rangoAbierto" @click="rangoAbierto = !rangoAbierto">
                    Rango
                </button>
            </div>

            <form v-if="rangoAbierto" class="grid grid-cols-2 gap-2 rounded-k14 bg-white p-3 shadow-e1" @submit.prevent="aplicarRango">
                <label class="flex min-w-0 flex-col gap-1 text-xs font-semibold text-suave">
                    Desde
                    <input v-model="desdeLibre" type="date" class="min-h-11 w-full min-w-0 rounded-k12 border border-linea bg-white px-3 text-base text-tinta focus:border-activo focus:outline-none focus:ring-0" />
                </label>
                <label class="flex min-w-0 flex-col gap-1 text-xs font-semibold text-suave">
                    Hasta
                    <input v-model="hastaLibre" type="date" class="min-h-11 w-full min-w-0 rounded-k12 border border-linea bg-white px-3 text-base text-tinta focus:border-activo focus:outline-none focus:ring-0" />
                </label>
                <p v-if="fechasCruzadas" class="col-span-2 text-sm text-peligro" role="alert">La fecha hasta no puede ser anterior a la fecha desde.</p>
                <button type="submit" class="k-btn-primario col-span-2 min-h-11 rounded-k12 px-4 text-sm font-semibold disabled:opacity-50" :disabled="!rangoAplicable">
                    Aplicar rango
                </button>
            </form>
            <p v-if="errorFechas" class="text-sm text-peligro" role="alert">{{ errorFechas }}</p>

            <div class="flex items-center gap-3 text-sm">
                <button type="button" class="flex min-h-10 items-center gap-1 font-medium text-kredix-negro" :aria-expanded="masAbierto" @click="masAbierto = !masAbierto">
                    Más filtros
                    <span v-if="secundariosActivos" class="rounded-full bg-kredix-negro px-1.5 text-[11px] font-bold text-white">{{ secundariosActivos }}</span>
                    <ChevronDown :size="16" :class="masAbierto ? 'rotate-180' : ''" />
                </button>
                <button v-if="hayFiltros" type="button" class="min-h-10 font-medium text-kredix-negro underline" @click="limpiarFiltros">Limpiar filtros</button>
                <span class="ml-auto tabular-nums text-kredix-gris">{{ tickets.total }} ticket{{ tickets.total === 1 ? '' : 's' }}</span>
            </div>

            <div v-if="masAbierto" class="flex flex-wrap items-center gap-1" role="group" aria-label="Tipo de cliente">
                <span class="mr-1 text-xs font-semibold text-suave">Tipo de cliente</span>
                <button v-for="ts in TIPOS_SERVICIO_FILTRO" :key="ts.etiqueta" type="button" :class="[CLASE_CHIP, tipoServicio === ts.valor ? 'border-purple-600 bg-purple-50 text-purple-700' : CHIP_INACTIVO]" :aria-pressed="tipoServicio === ts.valor" @click="filtrarTipoServicio(ts.valor)">
                    {{ ts.etiqueta }}
                </button>
            </div>
        </div>

        <p v-if="tickets.data.length === 0" class="text-sm text-kredix-gris">{{ hayFiltros ? 'Ningún ticket con estos filtros.' : 'No hay tickets todavia.' }}</p>

        <div v-else class="flex flex-col gap-2">
            <template v-for="t in tickets.data" :key="t.id">
            <h3 v-if="encabezadoDe[t.id]" class="px-1 pt-2 text-xs font-bold uppercase tracking-wider text-suave">{{ encabezadoDe[t.id] }}</h3>
            <Link
                :href="`/taller/${t.id}`"
                class="flex flex-col gap-1 rounded-xl border border-[#e3e8ee] bg-white p-3 shadow-[0_1px_3px_rgba(0,55,112,0.08)] active:bg-gray-50"
            >
                <div class="flex items-center gap-2">
                    <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="colorEstado(t.estado, t.cobro)"></span>
                    <p class="flex min-w-0 flex-1 items-center gap-1.5 font-semibold text-kredix-negro">
                        <span class="shrink-0 tabular-nums text-sm font-normal text-kredix-gris">#{{ t.id }}</span>
                        <span class="truncate">{{ t.cliente ?? 'Trabajo de la tienda' }}</span>
                        <span v-if="t.tipo_servicio === 'vip'" class="inline-flex shrink-0 items-center gap-0.5 rounded-full bg-purple-100 px-1.5 py-0.5 text-[10px] font-semibold text-purple-700"><Crown :size="10" />VIP</span>
                        <span v-if="t.incluye_armado" class="shrink-0 rounded bg-black px-1.5 py-0.5 text-[10px] font-bold text-white">+ ARMADO</span>
                    </p>
                    <span class="shrink-0 text-xs font-semibold" :class="t.estado === 'atendido' ? 'text-green-700' : 'text-orange-700'">{{ labelEstado(t.estado) }}</span>
                </div>
                <p class="truncate text-sm text-kredix-gris">{{ t.bici_marca_modelo }} · {{ t.mecanico ?? 'Sin técnico' }} · {{ formatFecha(t.fecha) }}</p>
                <div class="flex flex-wrap items-center gap-1 text-[11px] font-semibold empty:hidden">
                    <EtiquetaCompromiso v-if="t.estado === 'en_proceso'" :compromiso="t.compromiso" />
                    <span v-if="t.cobro?.estado === 'por_cobrar'" class="rounded-full bg-amber-100 px-2 py-0.5 text-amber-800" data-cobro>El cliente debe {{ formatMoney(t.cobro.saldo) }}</span>
                    <span v-else-if="t.cobro" class="rounded-full bg-green-100 px-2 py-0.5 text-green-700" data-cobro>Cobrado</span>
                    <span v-if="t.trabajado_en" class="rounded-full bg-sky-100 px-2 py-0.5 text-sky-800" data-trabajo-terminado-etiqueta>Trabajo terminado · sin cerrar · {{ formatFecha(t.trabajado_en).slice(0, 5) }}</span>
                    <span v-if="t.cortesia" class="rounded-full bg-gray-100 px-2 py-0.5 text-kredix-negro">Cortesía</span>
                    <span v-if="t.de_la_tienda" class="rounded-full bg-gray-100 px-2 py-0.5 text-kredix-negro">De la tienda</span>
                </div>
            </Link>
            </template>
        </div>

        <div v-if="tickets.last_page > 1" class="flex items-center justify-between rounded-xl bg-white p-3 shadow-[0_1px_3px_rgba(0,55,112,0.08)]">
            <button
                type="button"
                class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro disabled:opacity-40"
                :disabled="tickets.current_page <= 1"
                @click="irAPagina(tickets.current_page - 1)"
            >
                Anterior
            </button>
            <span class="text-sm text-kredix-gris">Pagina {{ tickets.current_page }} de {{ tickets.last_page }} — {{ tickets.total }} tickets</span>
            <button
                type="button"
                class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro disabled:opacity-40"
                :disabled="tickets.current_page >= tickets.last_page"
                @click="irAPagina(tickets.current_page + 1)"
            >
                Siguiente
            </button>
        </div>
    </div>
</template>
