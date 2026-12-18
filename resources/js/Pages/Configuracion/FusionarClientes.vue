<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { GitMerge } from '@lucide/vue';
import AppLayout from '../../Layouts/AppLayout.vue';
import { formatMoney } from '../../lib/formatMoney';

defineOptions({ layout: AppLayout });

// Confirmacion de fusion: la ficha que se queda recibe todo lo de la que se va. Muestra el saldo de las dos y el
// resultado (siempre la suma exacta), lo que se mueve y, campo por campo, que valor queda. Solo admin (backend).
const props = defineProps({
    queda: { type: Object, required: true },
    va: { type: Object, required: true },
    vista: { type: Object, required: true },
    usar: { type: Array, default: () => [] },
});

const ETIQUETAS = {
    nombre: 'Nombre',
    cedula: 'Cédula',
    telefono: 'Teléfono',
    email: 'Correo',
    direccion: 'Dirección',
    contacto_alterno_nombre: 'Contacto alterno',
    contacto_alterno_telefono: 'Tel. contacto alterno',
    usuario_responsable_id: 'Atendido por (id)',
    mensaje_pdf: 'Mensaje del PDF',
};

const MOVER = {
    movimientos: 'Movimientos (cargos, abonos, ajustes, gestiones)',
    planes: 'Planes de financiamiento',
    cuotas: 'Cuotas',
    media: 'Comprobantes y fotos',
    seriales: 'Seriales',
    tickets_taller: 'Tickets de taller',
    prospectos: 'Vínculos con prospectos',
};

// campos donde las dos fichas tienen valor distinto: ahi el usuario elige cual conservar
const enConflicto = computed(() => Object.entries(props.vista.campos).filter(([, c]) => c.queda && c.va && c.queda !== c.va).map(([k]) => k));

const usar = ref([...props.usar]);

function alternar(campo) {
    usar.value = usar.value.includes(campo) ? usar.value.filter((c) => c !== campo) : [...usar.value, campo];
    // recalcula la vista previa en el servidor con la nueva eleccion (nada se escribe)
    router.get('/configuracion/calidad-datos/fusionar', { queda: props.queda.id, va: props.va.id, usar: usar.value }, { preserveScroll: true, preserveState: true, replace: true });
}

const form = useForm({ queda: props.queda.id, va: props.va.id, usar: props.usar });
const confirmando = ref(false);

function fusionar() {
    form.usar = usar.value;
    form.post('/configuracion/calidad-datos/fusionar');
}
</script>

<template>
    <Head title="Fusionar fichas" />

    <div class="mx-auto flex max-w-4xl flex-col gap-4">
        <div class="flex items-center justify-between gap-3">
            <h1 class="flex items-center gap-2 text-xl font-semibold text-kredix-negro">
                <GitMerge :size="20" />
                Fusionar #{{ va.id }} en #{{ queda.id }}
            </h1>
            <Link href="/configuracion/calidad-datos" class="text-sm font-medium text-activo underline">Volver</Link>
        </div>

        <div class="grid grid-cols-1 gap-3 md:grid-cols-3">
            <div class="rounded-card bg-white p-4 shadow-card">
                <p class="text-xs uppercase text-exito">Se queda</p>
                <p class="mt-1 font-semibold text-kredix-negro">#{{ queda.id }} {{ queda.nombre }}</p>
                <p class="mt-2 text-xs text-suave">Saldo antes</p>
                <p class="text-lg font-semibold text-kredix-negro" data-saldo-queda>{{ formatMoney(vista.saldo_queda) }}</p>
            </div>
            <div class="rounded-card bg-white p-4 shadow-card">
                <p class="text-xs uppercase text-peligro">Se va (soft-delete)</p>
                <p class="mt-1 font-semibold text-kredix-negro">#{{ va.id }} {{ va.nombre }}</p>
                <p class="mt-2 text-xs text-suave">Saldo antes</p>
                <p class="text-lg font-semibold text-kredix-negro" data-saldo-va>{{ formatMoney(vista.saldo_va) }}</p>
            </div>
            <div class="rounded-card bg-marino p-4 text-white shadow-card">
                <p class="text-xs uppercase text-lateral-suave">Saldo después en #{{ queda.id }}</p>
                <p class="mt-1 text-2xl font-semibold" data-saldo-final>{{ formatMoney(vista.saldo_final) }}</p>
                <p class="mt-2 text-xs text-lateral-texto">Suma exacta de las dos fichas. Si no cuadra, no se fusiona nada.</p>
            </div>
        </div>

        <section class="rounded-card bg-white p-4 shadow-card">
            <h2 class="text-base font-semibold text-kredix-negro">Se mueve de #{{ va.id }} a #{{ queda.id }}</h2>
            <ul class="mt-2 grid grid-cols-1 gap-x-6 gap-y-1 text-sm md:grid-cols-2">
                <li v-for="(etiqueta, clave) in MOVER" :key="clave" class="flex justify-between border-b border-linea py-1.5">
                    <span class="text-suave">{{ etiqueta }}</span>
                    <strong class="text-kredix-negro">{{ vista.a_mover[clave] }}</strong>
                </li>
            </ul>
        </section>

        <section class="rounded-card bg-white p-4 shadow-card">
            <h2 class="text-base font-semibold text-kredix-negro">Cómo queda la ficha</h2>
            <p class="mt-1 text-xs text-kredix-gris">Los vacíos se completan con la otra ficha. Donde las dos tienen un valor distinto, por defecto se conserva el de la que se queda: toca "Usar este" para elegir el otro. Las notas de las dos se unen.</p>
            <div class="mt-3 flex flex-col divide-y divide-linea text-sm">
                <div v-for="(c, campo) in vista.campos" :key="campo" class="grid grid-cols-1 gap-1 py-2 md:grid-cols-[10rem_minmax(0,1fr)_minmax(0,1fr)]">
                    <span class="font-medium text-kredix-negro">{{ ETIQUETAS[campo] }}</span>
                    <span :class="c.origen === 'queda' ? 'text-kredix-negro' : 'text-suave line-through'">#{{ queda.id }}: {{ c.queda ?? '—' }}</span>
                    <span class="flex items-center justify-between gap-2" :class="c.origen === 'va' ? 'text-kredix-negro' : 'text-suave'">
                        <span>#{{ va.id }}: {{ c.va ?? '—' }}</span>
                        <button
                            v-if="enConflicto.includes(campo)"
                            type="button"
                            class="min-h-11 shrink-0 rounded-lg border px-3 text-xs font-medium"
                            :class="usar.includes(campo) ? 'border-activo bg-indigo-50 text-activo' : 'border-linea text-suave'"
                            @click="alternar(campo)"
                        >{{ usar.includes(campo) ? 'Usando este' : 'Usar este' }}</button>
                    </span>
                </div>
            </div>
        </section>

        <div class="flex flex-col items-stretch gap-2 md:flex-row md:justify-end">
            <p v-if="form.errors.va || form.errors.queda" class="text-sm text-peligro">{{ form.errors.va || form.errors.queda }}</p>
            <button v-if="!confirmando" type="button" class="min-h-11 rounded-lg bg-primario px-5 text-sm font-semibold text-white shadow-primario" @click="confirmando = true">
                Fusionar
            </button>
            <template v-else>
                <span class="self-center text-sm text-kredix-negro">La ficha #{{ va.id }} quedará eliminada (soft-delete). ¿Confirmas?</span>
                <button type="button" class="min-h-11 rounded-lg border border-linea px-4 text-sm" @click="confirmando = false">Cancelar</button>
                <button type="button" class="min-h-11 rounded-lg bg-peligro px-5 text-sm font-semibold text-white" :disabled="form.processing" data-confirmar-fusion @click="fusionar">
                    Sí, fusionar
                </button>
            </template>
        </div>
    </div>
</template>
