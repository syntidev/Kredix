<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ScanBarcode } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import { formatFecha } from '../../lib/formatFecha';

defineOptions({ layout: AppLayout });

// Lineas de venta de articulos que llevan serial y aun no tienen uno por unidad (incluye las que llegaron de
// ActivoPOS sin serial o con un serial repetido). El serial se carga en la ficha del cliente, en la misma linea.
defineProps({
    lineas: { type: Array, required: true },
});
</script>

<template>
    <Head title="Pendientes de serial" />

    <div class="mx-auto flex max-w-5xl flex-col gap-4">
        <div class="flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-xl font-semibold text-kredix-negro">
                <ScanBarcode :size="20" />
                Pendientes de serial
            </h1>
            <Link href="/configuracion" class="text-sm font-medium text-activo underline">Configuración</Link>
        </div>
        <p class="text-sm text-kredix-gris">Ventas de artículos con serial a las que les falta cargar uno o más seriales. Cárgalos en la ficha del cliente, en la línea de la venta.</p>

        <p v-if="!lineas.length" class="rounded-card bg-white p-4 text-sm text-kredix-gris shadow-card">No hay ventas pendientes de serial.</p>

        <ul v-else class="flex flex-col gap-2">
            <li v-for="l in lineas" :key="l.id" data-pendiente-serial class="grid grid-cols-1 gap-1 rounded-card bg-white px-4 py-3 text-sm shadow-card md:grid-cols-[110px_minmax(0,1fr)_auto]">
                <span class="text-kredix-gris">{{ formatFecha(l.fecha) }}</span>
                <span class="min-w-0 break-words">
                    {{ l.articulo }}
                    <span v-if="l.origen === 'activopos'" class="ml-1 rounded-full bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-800">Desde ActivoPOS{{ l.ticket ? ` · Ticket ${l.ticket}` : '' }}</span>
                    <Link :href="`/clientes/${l.cliente_id}`" class="block text-xs text-activo underline">{{ l.cliente }}</Link>
                </span>
                <span class="font-semibold text-amber-700 md:text-right">Faltan {{ l.faltan }} de {{ l.unidades }}</span>
            </li>
        </ul>
    </div>
</template>
