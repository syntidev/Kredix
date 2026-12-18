<script setup>
import { reactive } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Inbox } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import { formatMoney } from '../../lib/formatMoney';
import { formatFecha } from '../../lib/formatFecha';

defineOptions({ layout: AppLayout });

// Bandeja "Pendientes de ActivoPOS" (solo admin, gate 403 en el backend). Devoluciones y anulaciones hechas en
// ActivoPOS: Kredix NUNCA mueve dinero solo. "Aplicar" lleva a la ficha, donde se usan las herramientas de siempre
// (ajuste/devolucion -- nunca abono -- o eliminar la linea, que libera el serial); despues se marca aplicado aqui.
defineProps({
    eventos: { type: Array, required: true },
});

const descartes = reactive({});
const notas = reactive({});

function marcarAplicado(e) {
    if (!window.confirm('¿Ya aplicaste en la ficha la devolución/anulación de esta venta? Esto solo cierra el pendiente: no mueve dinero.')) return;
    router.post(`/activopos/pendientes/${e.id}/aplicado`, { nota: notas[e.id] || null }, { preserveScroll: true });
}

function descartar(e) {
    router.post(`/activopos/pendientes/${e.id}/descartar`, { motivo: descartes[e.id] || '' }, { preserveScroll: true });
}

const ETIQUETA_TIPO = { devolucion: 'Devolución', anulacion: 'Anulación' };
</script>

<template>
    <Head title="Pendientes de ActivoPOS" />

    <div class="mx-auto flex max-w-5xl flex-col gap-4">
        <div class="flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-xl font-semibold text-kredix-negro">
                <Inbox :size="20" />
                Pendientes de ActivoPOS
            </h1>
            <Link href="/configuracion" class="text-sm font-medium text-activo underline">Configuración</Link>
        </div>
        <p class="text-sm text-kredix-gris">
            Devoluciones y anulaciones registradas en ActivoPOS. Kredix no cambia ningún saldo solo: aplícalas en la ficha
            del cliente con <strong>Ajuste/devolución</strong> (nunca como abono) o eliminando la línea (libera el serial),
            y después márcalas como aplicadas.
        </p>

        <p v-if="!eventos.length" class="rounded-card bg-white p-4 text-sm text-kredix-gris shadow-card">No hay eventos de ActivoPOS.</p>

        <article
            v-for="e in eventos"
            :key="e.id"
            data-evento-activopos
            class="rounded-card bg-white p-4 shadow-card"
            :class="e.estado !== 'pendiente' ? 'opacity-70' : ''"
        >
            <div class="flex flex-wrap items-center gap-2">
                <span class="rounded-full px-2.5 py-1 text-xs font-semibold" :class="e.tipo === 'anulacion' ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-700'">{{ ETIQUETA_TIPO[e.tipo] ?? e.tipo }}</span>
                <span class="rounded-full bg-sky-100 px-2.5 py-1 text-xs font-medium text-sky-800">Ticket {{ e.ticket || '—' }}</span>
                <span v-if="e.estado !== 'pendiente'" class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-kredix-gris">
                    {{ e.estado === 'aplicado' ? 'Aplicado' : 'Descartado' }}{{ e.cerrado_por ? ` por ${e.cerrado_por}` : '' }}{{ e.cerrado_en ? ` el ${formatFecha(e.cerrado_en)}` : '' }}
                </span>
                <span class="ml-auto text-xs text-kredix-gris">Recibido {{ formatFecha(e.recibido) }}</span>
            </div>

            <div class="mt-2 text-sm text-kredix-negro">
                <Link v-if="e.cliente_id" :href="`/clientes/${e.cliente_id}`" class="font-semibold underline">{{ e.cliente || `Cliente #${e.cliente_id}` }}</Link>
                <span v-else class="text-kredix-gris">Venta no encontrada en Kredix</span>
                <span v-if="e.fecha_venta" class="text-kredix-gris"> · venta del {{ formatFecha(e.fecha_venta) }}</span>
            </div>
            <p v-if="e.motivo" class="mt-1 text-sm text-kredix-gris">Motivo en ActivoPOS: {{ e.motivo }}{{ e.cajero ? ` · ${e.cajero}` : '' }}</p>
            <p v-if="e.motivo_cierre" class="mt-1 text-sm text-kredix-gris">Nota de cierre: {{ e.motivo_cierre }}</p>

            <ul v-if="e.lineas.length" class="mt-3 flex flex-col gap-1.5">
                <li v-for="(l, i) in e.lineas" :key="i" class="grid grid-cols-1 gap-1 rounded-md bg-fondo px-3 py-2 text-sm md:grid-cols-[minmax(0,1fr)_auto]">
                    <span class="min-w-0 break-words">
                        {{ l.cantidad }} × {{ l.descripcion || `línea ${l.linea_ap} (sin enlazar)` }}
                        <span v-if="l.seriales.length" class="text-xs text-kredix-gris"> · serial {{ l.seriales.join(', ') }}</span>
                        <span v-if="l.anulada" class="ml-1 rounded-full bg-gray-200 px-2 py-0.5 text-xs">línea ya eliminada</span>
                    </span>
                    <span v-if="l.monto_linea !== null" class="tabular-nums text-kredix-gris">línea {{ formatMoney(l.monto_linea) }}</span>
                </li>
            </ul>
            <p v-else class="mt-2 text-sm text-kredix-gris">Toda la venta.</p>

            <div v-if="e.estado === 'pendiente'" class="mt-3 grid grid-cols-1 gap-2 md:grid-cols-2">
                <div class="flex flex-col gap-2">
                    <Link
                        v-if="e.cliente_id"
                        :href="`/clientes/${e.cliente_id}`"
                        class="flex min-h-11 items-center justify-center rounded-lg bg-kredix-negro px-4 text-sm font-semibold text-white"
                    >Aplicar en la ficha</Link>
                    <input v-model="notas[e.id]" type="text" maxlength="500" placeholder="Nota (opcional): qué se hizo" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro" />
                    <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-medium text-kredix-negro" @click="marcarAplicado(e)">Marcar aplicado</button>
                </div>
                <div class="flex flex-col gap-2">
                    <input v-model="descartes[e.id]" type="text" maxlength="500" placeholder="Motivo para descartar" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro" />
                    <button type="button" class="min-h-11 rounded-lg border border-red-200 px-4 text-sm font-medium text-red-700 disabled:opacity-50" :disabled="!(descartes[e.id] || '').trim()" @click="descartar(e)">Descartar</button>
                    <p v-if="$page.props.errors?.motivo" class="text-sm text-kredix-rojo">{{ $page.props.errors.motivo }}</p>
                </div>
            </div>
        </article>
    </div>
</template>
