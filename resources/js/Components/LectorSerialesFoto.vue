<script setup>
import { computed, ref } from 'vue';
import axios from 'axios';
import { ScanText, X } from '@lucide/vue';
import FotoInput from './FotoInput.vue';
import { convertirHeicSiEsNecesario, MENSAJE_HEIC_FALLO } from '../lib/convertirHeic';
import { comprimirImagenSiEsNecesario } from '../lib/forzarVertical';

// «Leer seriales de una foto o PDF» (Cargar seriales / Nueva compra). POST /seriales/leer NO guarda nada:
// muestra la lista para revisar y editar; los que ya estan vigentes en otra venta salen en rojo y no se aplican.
// Al aplicar emite {seriales, archivo}: el padre reparte uno por unidad y envia el archivo con su formulario
// (queda en el expediente de la compra como «Lista de seriales"). El padre solo lo monta si hay IA (lectorIa).
const emit = defineEmits(['aplicar']);

const abierto = ref(false);
const leyendo = ref(false);
const error = ref('');
const archivo = ref(null);
const filas = ref([]); // {serial, vigente}
const descartados = ref([]);

const normal = (s) => String(s ?? '').trim().toUpperCase();
const aplicables = computed(() => {
    const vistos = new Set();
    return filas.value.filter((f) => !f.vigente && normal(f.serial) !== '').map((f) => normal(f.serial)).filter((s) => (vistos.has(s) ? false : vistos.add(s)));
});

async function alElegir(archivos) {
    error.value = '';
    const convertido = await convertirHeicSiEsNecesario(archivos[0] ?? null);
    if (convertido === null) {
        error.value = MENSAJE_HEIC_FALLO;
        return;
    }
    archivo.value = await comprimirImagenSiEsNecesario(convertido);
    leyendo.value = true;
    filas.value = [];
    descartados.value = [];
    try {
        const datos = new FormData();
        datos.append('archivo', archivo.value);
        const { data } = await axios.post('/seriales/leer', datos);
        if (!data.disponible) {
            error.value = data.motivo ?? 'No se pudieron leer los seriales. Escríbelos a mano.';
            return;
        }
        filas.value = data.seriales.map((s) => ({ ...s }));
        descartados.value = data.descartados ?? [];
        if (filas.value.length === 0) error.value = 'No se encontraron seriales en el archivo. Escríbelos a mano.';
    } catch (e) {
        error.value = e?.response?.status === 429 ? 'Demasiadas lecturas seguidas. Espera un minuto.' : 'No se pudieron leer los seriales. Escríbelos a mano.';
    } finally {
        leyendo.value = false;
    }
}

function cerrar() {
    abierto.value = false;
    archivo.value = null;
    filas.value = [];
    descartados.value = [];
    error.value = '';
}

function aplicar() {
    emit('aplicar', { seriales: aplicables.value, archivo: archivo.value });
    cerrar();
}
</script>

<template>
    <div class="flex flex-col gap-2" data-lector-seriales @click.stop>
        <button v-if="!abierto" type="button" class="flex min-h-11 w-fit items-center gap-1.5 rounded-lg border border-sky-300 bg-sky-50 px-3 text-sm font-medium text-sky-900 active:bg-sky-100" @click.stop="abierto = true">
            <ScanText :size="16" aria-hidden="true" />
            Leer seriales de una foto o PDF
        </button>
        <div v-else class="flex flex-col gap-2 rounded-lg border border-sky-200 bg-sky-50/60 p-2">
            <div class="flex items-center justify-between">
                <span class="text-sm font-medium text-kredix-negro">Seriales desde foto o PDF</span>
                <button type="button" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris" aria-label="Cerrar lectura de seriales" @click.stop="cerrar"><X :size="16" /></button>
            </div>
            <FotoInput accept="image/*,application/pdf" :archivo="archivo" :procesando="leyendo ? 'Leyendo seriales…' : ''" @elegidos="alElegir" @quitar="cerrar" />
            <p v-if="error" class="text-sm text-amber-800" role="alert">{{ error }}</p>

            <template v-if="filas.length">
                <p class="text-xs text-kredix-gris">Revisa contra la foto y corrige si hace falta. Los marcados en rojo ya están registrados en otra venta y no se aplican.</p>
                <ul class="flex flex-col gap-1" data-seriales-leidos>
                    <li v-for="(f, i) in filas" :key="i" class="flex flex-col gap-0.5">
                        <div class="flex items-center gap-1">
                            <input
                                v-model="f.serial"
                                type="text"
                                autocapitalize="characters"
                                autocomplete="off"
                                :aria-label="`Serial leído ${i + 1}`"
                                :class="['min-h-11 w-full min-w-0 flex-1 rounded-lg border px-3 text-base uppercase text-kredix-negro focus:outline-none', f.vigente ? 'border-kredix-rojo bg-red-50 line-through' : 'border-gray-300 bg-white']"
                            />
                            <button type="button" class="flex min-h-11 min-w-11 items-center justify-center rounded-lg text-kredix-gris" :aria-label="`Quitar serial ${f.serial}`" @click.stop="filas.splice(i, 1)"><X :size="16" /></button>
                        </div>
                        <p v-if="f.vigente" class="text-xs text-kredix-rojo">Ya registrado en la {{ f.vigente }}.</p>
                    </li>
                </ul>
                <p v-if="descartados.length" class="text-xs text-kredix-gris">Descartados (códigos de barras, modelos): {{ descartados.join(', ') }}</p>
                <button type="button" class="min-h-11 rounded-lg bg-kredix-negro px-4 text-sm font-semibold text-white disabled:opacity-60" :disabled="aplicables.length === 0" @click.stop="aplicar">
                    Aplicar {{ aplicables.length }} serial(es)
                </button>
            </template>
        </div>
    </div>
</template>
