<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { Copy, IdCard, Phone, ShieldCheck, Users } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import StatCard from '../../Components/StatCard.vue';
import { formatMoney } from '../../lib/formatMoney';
import { formatFecha } from '../../lib/formatFecha';

defineOptions({ layout: AppLayout });

// Configuracion > Calidad de datos (solo admin, gate en el backend). Solo lectura: el unico camino a cambiar algo
// es "Revisar fusion", que abre la confirmacion con el saldo antes y despues.
const props = defineProps({
    resumen: { type: Object, required: true },
    grupos: { type: Array, required: true },
    ilegibles: { type: Array, required: true },
    sinCedula: { type: Array, required: true },
    sinTelefono: { type: Array, required: true },
    prospectos: { type: Array, required: true },
    compartidos: { type: Array, default: () => [] },
});

// por grupo: que ficha se queda y cual se va (por defecto: se queda la mas antigua, se va la siguiente)
const eleccion = reactive(Object.fromEntries(props.grupos.map((g, i) => [i, { queda: g.ids[0], va: g.ids[1] }])));

function elegir(i, rol, id) {
    const e = eleccion[i];
    if (rol === 'queda') {
        if (e.va === id) e.va = e.queda;
        e.queda = id;
    } else {
        if (e.queda === id) e.queda = e.va;
        e.va = id;
    }
}

function revisar(i) {
    router.get('/configuracion/calidad-datos/fusionar', { queda: eleccion[i].queda, va: eleccion[i].va });
}

const abierta = ref(null); // 'sinCedula' | 'sinTelefono' | null
</script>

<template>
    <Head title="Calidad de datos" />

    <div class="mx-auto flex max-w-5xl flex-col gap-4">
        <div class="flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-xl font-semibold text-kredix-negro">
                <ShieldCheck :size="20" />
                Calidad de datos
            </h1>
            <Link href="/configuracion" class="text-sm font-medium text-activo underline">Volver a Configuración</Link>
        </div>
        <p class="text-sm text-kredix-gris">
            Reporte de solo lectura. Nada se fusiona solo: en cada grupo eliges qué ficha se queda y cuál se va, y antes de
            fusionar ves el saldo de las dos y el resultado.
        </p>

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <StatCard label="Fichas completas" :value="resumen.pct_completas + ' %'" :icon="ShieldCheck" variant="verde"
                ayuda="Con cédula y teléfono a la vez." />
            <StatCard label="Clientes" :value="String(resumen.total)" :icon="Users" />
            <StatCard label="Con cédula" :value="String(resumen.con_cedula)" :icon="IdCard" variant="amarillo" />
            <StatCard label="Con teléfono" :value="String(resumen.con_telefono)" :icon="Phone" variant="amarillo" />
        </div>

        <section class="rounded-card bg-white p-4 shadow-card">
            <h2 class="flex items-center gap-2 text-base font-semibold text-kredix-negro">
                <Copy :size="18" />
                Posibles duplicados ({{ grupos.length }})
            </h2>
            <p v-if="!grupos.length" class="mt-2 text-sm text-kredix-gris">No hay posibles duplicados.</p>

            <div class="mt-3 flex flex-col gap-4">
                <article v-for="(g, i) in grupos" :key="g.ids.join('-')" class="rounded-lg border border-linea p-3" data-grupo>
                    <div class="flex flex-wrap gap-2">
                        <span v-for="m in g.motivos" :key="m" class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-medium text-amber-700">{{ m }}</span>
                    </div>

                    <div class="mt-2 flex flex-col gap-2">
                        <div
                            v-for="f in g.fichas"
                            :key="f.id"
                            class="grid grid-cols-1 gap-2 rounded-md bg-fondo p-2 text-sm md:grid-cols-[minmax(0,1fr)_auto]"
                        >
                            <div class="min-w-0">
                                <Link :href="`/clientes/${f.id}`" class="font-semibold text-kredix-negro underline">#{{ f.id }} {{ f.nombre }}</Link>
                                <span v-if="f.de_prospecto" class="ml-2 rounded-full bg-indigo-50 px-2 py-0.5 text-xs text-activo">Vino de prospecto{{ f.lote_prospecto ? ' · ' + f.lote_prospecto : '' }}</span>
                                <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-suave">
                                    <span>Cédula: {{ f.cedula || '—' }}</span>
                                    <span>Tel: {{ f.telefono || '—' }}</span>
                                    <span>Saldo: <strong class="text-kredix-negro">{{ formatMoney(f.saldo) }}</strong></span>
                                    <span>Movimientos: {{ f.movimientos }}</span>
                                    <span>Último: {{ f.ultimo_movimiento ? formatFecha(f.ultimo_movimiento) : '—' }}</span>
                                </div>
                            </div>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    class="min-h-11 rounded-lg border px-3 text-xs font-medium"
                                    :class="eleccion[i].queda === f.id ? 'border-exito bg-green-50 text-exito' : 'border-linea text-suave'"
                                    @click="elegir(i, 'queda', f.id)"
                                >Se queda</button>
                                <button
                                    type="button"
                                    class="min-h-11 rounded-lg border px-3 text-xs font-medium"
                                    :class="eleccion[i].va === f.id ? 'border-peligro bg-peligro-bg text-peligro' : 'border-linea text-suave'"
                                    @click="elegir(i, 'va', f.id)"
                                >Se va</button>
                            </div>
                        </div>
                    </div>

                    <div class="mt-3 flex justify-end">
                        <button
                            type="button"
                            class="min-h-11 rounded-lg bg-primario px-4 text-sm font-semibold text-white shadow-primario"
                            @click="revisar(i)"
                        >Revisar fusión #{{ eleccion[i].va }} → #{{ eleccion[i].queda }}</button>
                    </div>
                </article>
            </div>
        </section>

        <section class="rounded-card bg-white p-4 shadow-card">
            <h2 class="text-base font-semibold text-kredix-negro">Datos ilegibles ({{ ilegibles.length }})</h2>
            <p v-if="!ilegibles.length" class="mt-2 text-sm text-kredix-gris">Ninguno.</p>
            <ul class="mt-2 divide-y divide-linea text-sm">
                <li v-for="r in ilegibles" :key="r.id + r.campo" class="flex flex-wrap justify-between gap-2 py-2">
                    <Link :href="`/clientes/${r.id}`" class="font-medium underline">#{{ r.id }} {{ r.nombre }}</Link>
                    <span class="text-suave">{{ r.campo }}: <code>{{ r.valor }}</code> — {{ r.motivo }}</span>
                </li>
            </ul>
        </section>

        <section class="rounded-card bg-white p-4 shadow-card">
            <h2 class="text-base font-semibold text-kredix-negro">Prospectos del 200K que ya son cliente ({{ prospectos.length }})</h2>
            <p class="mt-1 text-xs text-kredix-gris">
                La cédula decide. <b>Seguro</b>: misma cédula, no promoverlo de nuevo; fusionarlo desde la ficha. <b>Posible</b>: mismo teléfono o correo
                sin cédula que lo confirme; revisar antes de fusionar. Con cédulas distintas nunca es la misma persona.
            </p>
            <ul class="mt-2 divide-y divide-linea text-sm">
                <li v-for="p in prospectos" :key="p.prospecto_id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                    <span class="flex items-center gap-2">
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold" :class="p.nivel === 'seguro' ? 'bg-green-50 text-green-800' : 'bg-amber-50 text-amber-800'">{{ p.nivel === 'seguro' ? 'Seguro' : 'Posible' }}</span>
                        Prospecto #{{ p.prospecto_id }} {{ p.prospecto }} <span class="text-suave">({{ p.lote || 'sin lote' }})</span>
                    </span>
                    <span class="text-suave">{{ p.motivo }} → <Link :href="`/clientes/${p.cliente_id}`" class="font-medium text-kredix-negro underline">#{{ p.cliente_id }} {{ p.cliente }}</Link></span>
                </li>
            </ul>
            <template v-if="compartidos.length > 0">
                <h3 class="mt-4 text-sm font-semibold text-kredix-negro">Teléfonos y correos compartidos ({{ compartidos.length }})</h3>
                <p class="mt-1 text-xs text-kredix-gris">Aparecen en 3 fichas o más (un organizador, un familiar, una tienda): no sirven para decir que dos fichas son la misma persona.</p>
                <ul class="mt-1 divide-y divide-linea text-sm">
                    <li v-for="c in compartidos" :key="c.tipo + c.valor" class="flex flex-wrap justify-between gap-2 py-1.5">
                        <span><span class="text-suave">{{ c.tipo }}:</span> <code>{{ c.valor }}</code></span>
                        <span class="text-suave">{{ c.fichas }} fichas</span>
                    </li>
                </ul>
            </template>
        </section>

        <section class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div v-for="lista in [{ id: 'sinCedula', titulo: 'Sin cédula', filas: sinCedula }, { id: 'sinTelefono', titulo: 'Sin teléfono', filas: sinTelefono }]" :key="lista.id" class="rounded-card bg-white p-4 shadow-card">
                <button type="button" class="flex min-h-11 w-full items-center justify-between text-left" @click="abierta = abierta === lista.id ? null : lista.id">
                    <h2 class="text-base font-semibold text-kredix-negro">{{ lista.titulo }} ({{ lista.filas.length }})</h2>
                    <span class="text-sm text-activo">{{ abierta === lista.id ? 'Ocultar' : 'Ver lista' }}</span>
                </button>
                <ul v-if="abierta === lista.id" class="mt-2 max-h-96 divide-y divide-linea overflow-y-auto text-sm">
                    <li v-for="c in lista.filas" :key="c.id" class="py-1.5">
                        <Link :href="`/clientes/${c.id}`" class="underline">#{{ c.id }} {{ c.nombre }}</Link>
                        <span class="ml-2 text-xs text-suave">{{ c.cedula || c.telefono || '' }}</span>
                    </li>
                </ul>
            </div>
        </section>
    </div>
</template>
