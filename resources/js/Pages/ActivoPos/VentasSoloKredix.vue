<script setup>
import { ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { PackageSearch } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import { formatMoney } from '../../lib/formatMoney';
import { formatFecha } from '../../lib/formatFecha';

defineOptions({ layout: AppLayout });

// "Ventas solo en Kredix" (solo admin): compras registradas directo en Kredix desde el arranque del puente. ActivoPOS
// no las conoce, asi que su stock quedo alto: esta lista es para ajustar el inventario alla.
const props = defineProps({
    arranque: { type: String, default: null },
    desde: { type: String, required: true },
    hasta: { type: String, required: true },
    lineas: { type: Array, required: true },
    porArticulo: { type: Array, required: true },
});

const desde = ref(props.desde);
const hasta = ref(props.hasta);

function filtrar() {
    router.get('/activopos/ventas-solo-kredix', { desde: desde.value, hasta: hasta.value }, { preserveState: true });
}
</script>

<template>
    <Head title="Ventas solo en Kredix" />

    <div class="mx-auto flex max-w-5xl flex-col gap-4">
        <div class="flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-xl font-semibold text-kredix-negro">
                <PackageSearch :size="20" />
                Ventas solo en Kredix
            </h1>
            <Link href="/configuracion" class="text-sm font-medium text-activo underline">Configuración</Link>
        </div>
        <p class="text-sm text-kredix-gris">
            Ventas registradas directo en Kredix (no vinieron de ActivoPOS). El inventario de ActivoPOS no las descontó:
            úsala para ajustar el stock allá.
        </p>

        <p v-if="!arranque" data-sin-arranque class="rounded-card border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
            Falta la fecha de arranque del puente con ActivoPOS. Configúrala en Configuración › ActivoPOS.
        </p>
        <p v-else class="text-xs text-kredix-gris">Puente activo desde el {{ formatFecha(arranque) }}: antes de esa fecha no se lista nada.</p>

        <form class="grid grid-cols-2 gap-2 rounded-card bg-white p-4 shadow-card md:grid-cols-[1fr_1fr_auto]" @submit.prevent="filtrar">
            <label class="flex flex-col gap-1 text-sm font-medium text-kredix-negro">Desde
                <input v-model="desde" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base" />
            </label>
            <label class="flex flex-col gap-1 text-sm font-medium text-kredix-negro">Hasta
                <input v-model="hasta" type="date" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base" />
            </label>
            <button type="submit" class="col-span-2 min-h-11 self-end rounded-lg bg-kredix-negro px-4 text-sm font-semibold text-white md:col-span-1">Ver</button>
        </form>

        <section v-if="porArticulo.length" class="rounded-card bg-white p-4 shadow-card">
            <h2 class="text-base font-semibold text-kredix-negro">Por artículo (a descontar en ActivoPOS)</h2>
            <ul class="mt-2 flex flex-col divide-y divide-gray-100">
                <li v-for="a in porArticulo" :key="a.articulo" class="flex items-center justify-between gap-3 py-2 text-sm">
                    <span class="min-w-0 break-words">{{ a.articulo }}</span>
                    <span class="shrink-0 tabular-nums font-semibold">{{ a.cantidad }} <span class="font-normal text-kredix-gris">({{ a.lineas }} venta{{ a.lineas === 1 ? '' : 's' }})</span></span>
                </li>
            </ul>
        </section>

        <section class="rounded-card bg-white p-4 shadow-card">
            <h2 class="text-base font-semibold text-kredix-negro">Detalle ({{ lineas.length }})</h2>
            <p v-if="!lineas.length" class="mt-2 text-sm text-kredix-gris">No hay ventas registradas solo en Kredix en este rango.</p>
            <ul class="mt-2 flex flex-col gap-2">
                <li v-for="l in lineas" :key="l.id" data-linea-solo-kredix class="grid grid-cols-1 gap-1 rounded-md bg-fondo px-3 py-2 text-sm md:grid-cols-[110px_minmax(0,1fr)_auto]">
                    <span class="text-kredix-gris">{{ formatFecha(l.fecha) }}</span>
                    <span class="min-w-0 break-words">
                        {{ l.cantidad }} × {{ l.articulo }}
                        <span v-if="l.contado" class="ml-1 rounded-full bg-green-100 px-2 py-0.5 text-xs text-green-700">Contado</span>
                        <span v-if="l.seriales.length" class="block text-xs text-kredix-gris">serial {{ l.seriales.join(', ') }}</span>
                        <Link :href="`/clientes/${l.cliente_id}`" class="block text-xs text-activo underline">{{ l.cliente }}</Link>
                    </span>
                    <span class="tabular-nums md:text-right">{{ formatMoney(l.monto) }}<span v-if="l.registrado_por" class="block text-xs text-kredix-gris">{{ l.registrado_por }}</span></span>
                </li>
            </ul>
        </section>
    </div>
</template>
