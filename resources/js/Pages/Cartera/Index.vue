<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { UserCheck, Users, Wallet } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import StatCard from '../../Components/StatCard.vue';
import { barraDias, colorDias } from '../../lib/colorDias';
import { formatFecha } from '../../lib/formatFecha';
import { formatMoney } from '../../lib/formatMoney';

defineOptions({ layout: AppLayout });

const props = defineProps({
    clientes: { type: Object, required: true },
    esAdmin: { type: Boolean, required: true },
    q: { type: String, default: '' },
    filtroDias: { type: String, default: null },
    montoMin: { type: String, default: null },
    montoMax: { type: String, default: null },
    totalCarteraActiva: { type: Number, default: null },
    clientesConSaldo: { type: Number, required: true },
    clientesRequierenSeguimiento: { type: Number, default: null },
    responsable: { type: String, default: null },
    usuarios: { type: Array, default: () => [] },
});

const search = ref(props.q ?? '');
let searchTimeout = null;
const montoMinInput = ref(props.montoMin ?? '');
const montoMaxInput = ref(props.montoMax ?? '');
let montoTimeout = null;

const filtrosDias = [
    { valor: 'reciente', etiqueta: 'Con abono reciente' },
    { valor: 'sin_reciente', etiqueta: 'Sin abono reciente' },
    { valor: 'fria', etiqueta: '90+ dias sin abonar' },
    { valor: 'nunca', etiqueta: 'Nunca abonaron' },
];

function irA(cambios) {
    const params = {
        q: search.value || undefined,
        filtro_dias: props.filtroDias || undefined,
        monto_min: montoMinInput.value || undefined,
        monto_max: montoMaxInput.value || undefined,
        responsable: props.responsable || undefined,
        page: 1,
        ...cambios,
    };
    Object.keys(params).forEach((k) => (params[k] === null || params[k] === undefined) && delete params[k]);

    router.get('/cartera', params, { preserveState: true, preserveScroll: true, replace: true });
}

function onSearchInput() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => irA({}), 300);
}

function onMontoInput() {
    clearTimeout(montoTimeout);
    montoTimeout = setTimeout(() => irA({}), 300);
}

function elegirFiltroDias(valor) {
    irA({ filtro_dias: props.filtroDias === valor ? undefined : valor });
}

function alternarSinResponsable() {
    irA({ responsable: props.responsable === 'sin_asignar' ? undefined : 'sin_asignar' });
}

// asignar responsable en lote (solo admin; el backend lo exige con 403). La seleccion vive en esta pagina:
// cambiar de pagina o de filtro la conserva, asi se pueden juntar clientes de varias paginas
const seleccion = ref([]);
const responsableLote = ref('');
const asignando = ref(false);
const mensajeLote = ref('');
const idsPagina = computed(() => props.clientes.data.map((c) => c.id));
const paginaCompleta = computed(() => idsPagina.value.length > 0 && idsPagina.value.every((id) => seleccion.value.includes(id)));

function alternarSeleccion(id) {
    seleccion.value = seleccion.value.includes(id) ? seleccion.value.filter((x) => x !== id) : [...seleccion.value, id];
}

function alternarPagina() {
    seleccion.value = paginaCompleta.value
        ? seleccion.value.filter((id) => !idsPagina.value.includes(id))
        : [...new Set([...seleccion.value, ...idsPagina.value])];
}

function asignarEnLote() {
    if (seleccion.value.length === 0 || responsableLote.value === '') return;
    const usuarioId = responsableLote.value === 'ninguno' ? null : Number(responsableLote.value);
    const nombre = usuarioId === null ? 'Sin asignar' : props.usuarios.find((u) => u.id === usuarioId)?.name;
    const cuantos = seleccion.value.length;
    asignando.value = true;
    router.post('/cartera/asignar-responsable', { cliente_ids: seleccion.value, usuario_responsable_id: usuarioId }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            mensajeLote.value = `${cuantos} ${cuantos === 1 ? 'cliente asignado' : 'clientes asignados'} a ${nombre}.`;
            seleccion.value = [];
            responsableLote.value = '';
        },
        onError: (errores) => {
            mensajeLote.value = Object.values(errores)[0] ?? 'No se pudo asignar.';
        },
        onFinish: () => {
            asignando.value = false;
        },
    });
}

function irAPagina(pagina) {
    irA({ page: pagina });
}

// export respeta el filtro de monto activo -- mismos query params, el
// guard real es el middleware es_admin de la ruta, no este boton
function urlExportar() {
    const params = new URLSearchParams();
    if (montoMinInput.value) params.set('monto_min', montoMinInput.value);
    if (montoMaxInput.value) params.set('monto_max', montoMaxInput.value);
    const query = params.toString();
    return `/cartera/exportar${query ? `?${query}` : ''}`;
}

</script>

<template>
    <Head title="Cartera" />

    <div class="mx-auto flex max-w-3xl flex-col gap-4">
        <h1 class="text-xl font-semibold text-kredix-negro">Cartera general</h1>

        <input
            v-model="search"
            type="search"
            placeholder="Buscar por nombre, cedula o telefono..."
            class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
            @input="onSearchInput"
        />

        <div class="flex flex-wrap gap-2">
            <button
                v-for="f in filtrosDias"
                :key="f.valor"
                type="button"
                class="min-h-9 shrink-0 rounded-full border px-3 py-1.5 text-sm font-medium"
                :class="filtroDias === f.valor ? 'border-kredix-negro bg-kredix-negro text-white' : 'border-gray-300 text-kredix-negro'"
                @click="elegirFiltroDias(f.valor)"
            >
                {{ f.etiqueta }}
            </button>
        </div>

        <div class="flex items-center gap-2">
            <input
                v-model="montoMinInput"
                type="number"
                step="0.01"
                min="0"
                placeholder="Monto minimo"
                class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                @input="onMontoInput"
            />
            <span class="shrink-0 text-sm text-kredix-gris">a</span>
            <input
                v-model="montoMaxInput"
                type="number"
                step="0.01"
                min="0"
                placeholder="Monto maximo"
                class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                @input="onMontoInput"
            />
        </div>

        <div v-if="esAdmin" class="flex flex-wrap gap-2">
            <button
                type="button"
                class="min-h-9 shrink-0 rounded-full border px-3 py-1.5 text-sm font-medium"
                :class="responsable === 'sin_asignar' ? 'border-kredix-negro bg-kredix-negro text-white' : 'border-gray-300 text-kredix-negro'"
                @click="alternarSinResponsable"
            >
                Sin responsable
            </button>
        </div>

        <Link href="/cartera/whatsapp-lote" class="flex min-h-11 w-fit items-center gap-2 self-start rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro active:bg-gray-100">
            WhatsApp en lote
        </Link>

        <a v-if="esAdmin" :href="urlExportar()" class="flex min-h-11 w-fit items-center gap-2 self-start rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro active:bg-gray-100">
            Exportar a Excel
        </a>

        <p v-if="clientes.total === 0" class="text-sm text-kredix-gris">Sin clientes para estos filtros.</p>

        <div v-if="clientes.total > 0" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <StatCard v-if="esAdmin" label="Cartera activa" :value="formatMoney(totalCarteraActiva)" :icon="Wallet" variant="rojo" tamano="grande" />
            <StatCard v-else label="Clientes que requieren seguimiento" :value="String(clientesRequierenSeguimiento)" :icon="UserCheck" variant="rojo" tamano="grande" />
            <StatCard label="Clientes con saldo" :value="String(clientesConSaldo)" :icon="Users" variant="negro" ayuda="Fichas vigentes que deben más de $0.00. Es la misma cifra que el Home." />
        </div>

        <!-- barra de asignacion en lote (solo admin) -->
        <div v-if="esAdmin && clientes.total > 0" class="flex flex-col gap-2 rounded-card bg-white p-3 shadow-card-sm sm:flex-row sm:items-center">
            <p class="shrink-0 text-sm text-kredix-negro"><b class="tabular-nums">{{ seleccion.length }}</b> seleccionados</p>
            <select v-model="responsableLote" aria-label="Responsable a asignar" class="min-h-11 w-full rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none sm:flex-1">
                <option value="">Asignar responsable…</option>
                <option v-for="u in usuarios" :key="u.id" :value="String(u.id)">{{ u.name }}</option>
                <option value="ninguno">Quitar responsable (sin asignar)</option>
            </select>
            <button
                type="button"
                class="min-h-11 shrink-0 rounded-lg bg-kredix-negro px-4 text-sm font-semibold text-white disabled:opacity-40"
                :disabled="seleccion.length === 0 || responsableLote === '' || asignando"
                @click="asignarEnLote"
            >
                Asignar
            </button>
            <button v-if="seleccion.length > 0" type="button" class="min-h-11 shrink-0 rounded-lg border border-gray-300 px-3 text-sm text-kredix-gris" @click="seleccion = []">Limpiar</button>
        </div>
        <p v-if="mensajeLote" class="text-sm text-kredix-negro" role="status">{{ mensajeLote }}</p>

        <div v-if="clientes.total > 0" class="overflow-hidden rounded-card bg-white shadow-card-sm">
            <table class="w-full table-fixed text-left text-sm">
                <colgroup>
                    <col class="w-2" />
                    <col v-if="esAdmin" class="w-9" />
                    <col />
                    <col class="w-[96px]" />
                    <!-- en movil (<640 px) no cabe con la casilla de seleccion: el ultimo abono se ve en la ficha -->
                    <col class="hidden w-[104px] sm:table-column" />
                    <col class="w-[64px]" />
                </colgroup>
                <thead class="bg-gray-100 text-xs uppercase text-kredix-gris">
                    <tr>
                        <th class="p-0"></th>
                        <th v-if="esAdmin" class="p-0 text-center">
                            <label class="flex min-h-11 items-center justify-center">
                                <input type="checkbox" :checked="paginaCompleta" aria-label="Seleccionar toda la pagina" class="h-5 w-5" @change="alternarPagina" />
                            </label>
                        </th>
                        <th class="px-2 py-2">Cliente</th>
                        <th class="px-2 py-2 text-right">Saldo pendiente</th>
                        <th class="hidden px-2 py-2 sm:table-cell">Ultimo abono</th>
                        <th class="px-2 py-2 text-right">Dias sin abonar</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(c, idx) in clientes.data" :key="c.id" class="cursor-pointer border-t border-gray-100 active:bg-gray-100" :class="idx % 2 === 1 ? 'bg-gray-50' : 'bg-white'" @click="router.visit(`/clientes/${c.id}`)">
                        <td class="p-0"><div class="h-full min-h-[2.5rem] w-2" :class="c.saldoPendiente > 0 ? barraDias(c.diasDesdeUltimoAbono) : 'bg-gray-200'"></div></td>
                        <td v-if="esAdmin" class="p-0 text-center" @click.stop>
                            <label class="flex min-h-11 items-center justify-center">
                                <input type="checkbox" :checked="seleccion.includes(c.id)" :aria-label="`Seleccionar a ${c.nombre}`" class="h-5 w-5" @change="alternarSeleccion(c.id)" />
                            </label>
                        </td>
                        <td class="break-words px-2 py-2 font-medium text-kredix-negro">
                            {{ c.nombre }}
                            <span class="block text-xs font-normal text-kredix-gris">{{ c.responsable ?? 'Sin responsable' }}</span>
                        </td>
                        <td class="tabular-nums whitespace-nowrap px-2 py-2 text-right font-medium text-kredix-rojo">{{ formatMoney(c.saldoPendiente) }}</td>
                        <td class="hidden break-words px-2 py-2 text-kredix-gris sm:table-cell">{{ c.ultimoAbonoFecha ? formatFecha(c.ultimoAbonoFecha) : 'nunca' }}</td>
                        <td class="break-words px-2 py-2 text-right font-medium" :class="c.saldoPendiente > 0 ? colorDias(c.diasDesdeUltimoAbono) : 'text-kredix-gris'">{{ c.diasDesdeUltimoAbono ?? 'nunca' }}</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="clientes.last_page > 1" class="flex items-center justify-between rounded-card bg-white p-3 shadow-card-sm">
            <button
                type="button"
                class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro disabled:opacity-40"
                :disabled="clientes.current_page <= 1"
                @click="irAPagina(clientes.current_page - 1)"
            >
                Anterior
            </button>
            <span class="text-sm text-kredix-gris">Pagina {{ clientes.current_page }} de {{ clientes.last_page }} — {{ clientes.total }} clientes</span>
            <button
                type="button"
                class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro disabled:opacity-40"
                :disabled="clientes.current_page >= clientes.last_page"
                @click="irAPagina(clientes.current_page + 1)"
            >
                Siguiente
            </button>
        </div>
    </div>
</template>
