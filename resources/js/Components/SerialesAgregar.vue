<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import LectorSerialesFoto from './LectorSerialesFoto.vue';

// "Agregar serial" de una linea de cargo con menos seriales vigentes que unidades (cantidad entera).
// Abre tantos campos como faltan; las reglas (normalizado, sin duplicados vigentes) las pone el servidor.
const props = defineProps({
    movimiento: { type: Object, required: true },
    // boton «Leer seriales de una foto o PDF»: solo con la lectura IA disponible
    lectorIa: { type: Boolean, default: false },
});

const faltan = computed(() => {
    const m = props.movimiento;
    const cantidad = parseFloat(m.cantidad);
    if (m.tipo !== 'cargo' || !Number.isInteger(cantidad)) return 0;
    return Math.max(0, cantidad - (m.seriales?.length ?? 0));
});

const abierto = ref(false);
const valores = ref([]);
const errores = ref({});
const guardando = ref(false);
// lectura desde foto/PDF: el archivo viaja con «Guardar seriales» y queda en el expediente de la compra
const archivoSeriales = ref(null);
const sobrantes = ref([]);

function abrir() {
    valores.value = Array.from({ length: faltan.value }, () => '');
    errores.value = {};
    archivoSeriales.value = null;
    sobrantes.value = [];
    abierto.value = true;
}

// reparte uno por unidad, en orden, solo en los campos vacios; lo que no cabe queda listado
function aplicarLeidos({ seriales, archivo }) {
    const yaPuestos = new Set(valores.value.map((v) => v.trim().toUpperCase()).filter(Boolean));
    const cola = seriales.filter((s) => !yaPuestos.has(s));
    valores.value = valores.value.map((v) => (v.trim() === '' && cola.length ? cola.shift() : v));
    sobrantes.value = cola;
    archivoSeriales.value = archivo;
}

function guardar() {
    guardando.value = true;
    const datos = archivoSeriales.value ? { seriales: valores.value, archivo_seriales: archivoSeriales.value } : { seriales: valores.value };
    router.post(`/movimientos/${props.movimiento.id}/seriales`, datos, {
        preserveScroll: true,
        forceFormData: !!archivoSeriales.value,
        onSuccess: () => { abierto.value = false; },
        onError: (e) => { errores.value = e; },
        onFinish: () => { guardando.value = false; },
    });
}
</script>

<template>
    <div v-if="faltan > 0" class="flex flex-col gap-2" data-agregar-serial @click.stop>
        <button v-if="!abierto" type="button" class="min-h-11 w-fit rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro active:bg-gray-100" @click.stop="abrir">
            Agregar serial
        </button>
        <template v-else>
            <LectorSerialesFoto v-if="lectorIa" @aplicar="aplicarLeidos" />
            <div v-for="(_, j) in valores" :key="j" class="flex flex-col gap-1">
                <label :for="`nuevo-serial-${movimiento.id}-${j}`" class="text-sm font-medium text-kredix-negro">Serial {{ valores.length > 1 ? `faltante ${j + 1}` : '' }}</label>
                <input
                    :id="`nuevo-serial-${movimiento.id}-${j}`"
                    v-model="valores[j]"
                    type="text"
                    autocapitalize="characters"
                    autocomplete="off"
                    placeholder="Número de serie"
                    class="min-h-11 rounded-lg border border-gray-300 px-3 text-base uppercase text-kredix-negro focus:border-kredix-rojo focus:outline-none"
                />
                <p v-if="errores[`seriales.${j}`]" class="text-sm text-kredix-rojo">{{ errores[`seriales.${j}`] }}</p>
            </div>
            <p v-if="sobrantes.length" class="text-sm text-amber-800" data-seriales-sobrantes>Sobran (no hay más unidades): {{ sobrantes.join(', ') }}</p>
            <p v-if="archivoSeriales" class="text-xs text-kredix-gris">El archivo se guardará en Documentos de esta compra.</p>
            <p v-if="errores.archivo_seriales" class="text-sm text-kredix-rojo">{{ errores.archivo_seriales }}</p>
            <p v-if="errores.seriales || errores.cantidad" class="text-sm text-kredix-rojo">{{ errores.seriales ?? errores.cantidad }}</p>
            <div class="flex gap-2">
                <button type="button" class="min-h-11 rounded-lg bg-kredix-negro px-4 text-sm font-semibold text-white disabled:opacity-60" :disabled="guardando" @click.stop="guardar">Guardar seriales</button>
                <button type="button" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm text-kredix-negro" @click.stop="abierto = false">Cancelar</button>
            </div>
        </template>
    </div>
</template>
