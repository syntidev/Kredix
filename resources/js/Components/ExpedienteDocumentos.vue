<script setup>
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { FileText, Paperclip, Trash2, X } from '@lucide/vue';
import ComprobanteLightbox from './ComprobanteLightbox.vue';
import FotoInput from './FotoInput.vue';
import { convertirHeicSiEsNecesario, MENSAJE_HEIC_FALLO } from '../lib/convertirHeic';
import { comprimirImagenSiEsNecesario } from '../lib/forzarVertical';
import { abrirPdf } from '../lib/abrirPdf';
import { formatFecha } from '../lib/formatFecha';

// Expediente de documentos del cliente (ficha): lo subido aqui + los comprobantes de sus abonos (solo lectura).
// Imagenes con ComprobanteLightbox (carrusel entre las del mismo registro), PDF con abrirPdf (pestaña nueva o
// hoja de compartir en la PWA de iOS). Quitar: solo admin (el servidor decide 'eliminable' y lo vuelve a exigir).
const props = defineProps({
    clienteId: { type: Number, required: true },
    documentos: { type: Array, default: () => [] },
    tipos: { type: Object, required: true },
    // cargos del cliente para ligar el documento a una compra (opcional)
    compras: { type: Array, default: () => [] },
});

const abierto = ref(false);
const procesando = ref('');
const errorArchivo = ref('');
const form = useForm({ archivos: [], tipo: '', nota: '', movimiento_cuenta_id: '' });

const MAX_BYTES = 10 * 1024 * 1024;

async function alElegir(archivos) {
    errorArchivo.value = '';
    procesando.value = 'Preparando archivos…';
    try {
        for (const original of archivos) {
            const convertido = await convertirHeicSiEsNecesario(original);
            if (convertido === null) {
                errorArchivo.value = MENSAJE_HEIC_FALLO;
                continue;
            }
            const listo = await comprimirImagenSiEsNecesario(convertido);
            if (listo.size > MAX_BYTES) {
                errorArchivo.value = `«${listo.name}» pesa más de 10 MB.`;
                continue;
            }
            if (form.archivos.length < 10) form.archivos.push(listo);
        }
    } finally {
        procesando.value = '';
    }
}

function quitarElegido(i) {
    form.archivos.splice(i, 1);
}

function cancelar() {
    form.reset();
    form.clearErrors();
    errorArchivo.value = '';
    abierto.value = false;
}

function subir() {
    form.transform((d) => ({ ...d, movimiento_cuenta_id: d.movimiento_cuenta_id || null }))
        .post(`/clientes/${props.clienteId}/documentos`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => cancelar(),
        });
}

const erroresArchivos = computed(() => Object.entries(form.errors).filter(([k]) => k.startsWith('archivos')).map(([, v]) => v));

// --- ver ---
const lightboxFotos = ref([]);
const lightboxIndice = ref(0);

function ver(doc) {
    if (doc.es_pdf) {
        abrirPdf(doc.url, doc.nombre);
        return;
    }
    // carrusel: las imagenes del mismo registro (misma compra/abono, o las generales del cliente)
    const grupo = props.documentos.filter((d) => d.grupo === doc.grupo && !d.es_pdf);
    lightboxFotos.value = grupo.map((d) => d.url);
    lightboxIndice.value = Math.max(0, grupo.findIndex((d) => d.clave === doc.clave));
}

function cerrarLightbox() {
    lightboxFotos.value = [];
}

const imgRota = ref({});

function quitar(doc) {
    if (!window.confirm(`¿Quitar «${doc.tipo_etiqueta}» del expediente? Queda registrado en la bitácora.`)) return;
    router.delete(`/documentos/${doc.id}`, { preserveScroll: true });
}
</script>

<template>
    <section class="flex flex-col gap-3" data-expediente>
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-lg font-semibold text-kredix-negro">Documentos <span class="text-sm font-normal text-kredix-gris">({{ documentos.length }})</span></h2>
            <button v-if="!abierto" type="button" class="flex min-h-11 items-center gap-1.5 rounded-lg border border-gray-300 px-3 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="abierto = true">
                <Paperclip :size="16" aria-hidden="true" />
                Subir documento
            </button>
        </div>

        <form v-if="abierto" class="grid grid-cols-1 gap-3 rounded-xl border border-[#e3e8ee] bg-white p-3 shadow-[0_1px_3px_rgba(0,55,112,0.08)] md:grid-cols-2" @submit.prevent="subir">
            <div class="flex flex-col gap-1">
                <label for="doc-tipo" class="text-sm font-medium text-kredix-negro">Tipo</label>
                <select id="doc-tipo" v-model="form.tipo" required class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                    <option value="" disabled>Elige el tipo</option>
                    <option v-for="(etiqueta, clave) in tipos" :key="clave" :value="clave">{{ etiqueta }}</option>
                </select>
                <p v-if="form.errors.tipo" class="text-sm text-kredix-rojo">{{ form.errors.tipo }}</p>
            </div>
            <div class="flex flex-col gap-1">
                <label for="doc-compra" class="text-sm font-medium text-kredix-negro">Compra <span class="font-normal text-kredix-gris">(opcional)</span></label>
                <select id="doc-compra" v-model="form.movimiento_cuenta_id" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none">
                    <option value="">General del cliente</option>
                    <option v-for="c in compras" :key="c.id" :value="c.id">{{ c.descripcion }} · {{ formatFecha(c.fecha) }}</option>
                </select>
            </div>
            <div class="flex flex-col gap-1 md:col-span-2">
                <label for="doc-nota" class="text-sm font-medium text-kredix-negro">Nota <span class="font-normal text-kredix-gris">(opcional)</span></label>
                <input id="doc-nota" v-model="form.nota" type="text" maxlength="200" placeholder="Ej. firmado en tienda" class="min-h-11 rounded-lg border border-gray-300 px-3 text-base text-kredix-negro focus:border-kredix-rojo focus:outline-none" />
            </div>
            <div class="flex flex-col gap-2 md:col-span-2">
                <span class="text-sm font-medium text-kredix-negro">Archivos <span class="font-normal text-kredix-gris">(imagen o PDF, hasta 10 MB c/u)</span></span>
                <FotoInput multiple accept="image/*,application/pdf" :procesando="procesando" @elegidos="alElegir" />
                <ul v-if="form.archivos.length" class="flex flex-col gap-1">
                    <li v-for="(a, i) in form.archivos" :key="i" class="flex items-center gap-2 rounded-lg bg-gray-50 px-2 py-1 text-sm text-kredix-negro">
                        <FileText v-if="a.type === 'application/pdf'" :size="16" class="shrink-0 text-kredix-rojo" aria-hidden="true" />
                        <span class="min-w-0 flex-1 truncate">{{ a.name }}</span>
                        <button type="button" class="flex min-h-11 min-w-11 items-center justify-center text-kredix-rojo" :aria-label="`Quitar ${a.name}`" @click="quitarElegido(i)"><X :size="16" /></button>
                    </li>
                </ul>
                <p v-if="errorArchivo" class="text-sm text-kredix-rojo">{{ errorArchivo }}</p>
                <p v-for="(e, i) in erroresArchivos" :key="i" class="text-sm text-kredix-rojo">{{ e }}</p>
            </div>
            <div class="flex gap-2 md:col-span-2">
                <button type="button" class="min-h-11 flex-1 rounded-2xl border border-gray-300 text-sm font-medium text-kredix-negro active:bg-gray-100" @click="cancelar">Cancelar</button>
                <button type="submit" class="min-h-11 flex-1 rounded-2xl bg-kredix-negro text-sm font-semibold text-white disabled:opacity-60" :disabled="form.processing || !!procesando || form.archivos.length === 0 || !form.tipo">
                    {{ form.processing ? 'Subiendo…' : `Subir ${form.archivos.length || ''}`.trim() }}
                </button>
            </div>
        </form>

        <p v-if="documentos.length === 0 && !abierto" class="rounded-xl border border-dashed border-gray-300 p-4 text-sm text-kredix-gris">
            Sin documentos. Sube la cédula, el contrato, la factura del proveedor o cualquier soporte de este cliente.
        </p>

        <ul v-else class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
            <li v-for="d in documentos" :key="d.clave" class="flex items-center gap-3 rounded-xl border border-[#e3e8ee] bg-white p-2 shadow-[0_1px_3px_rgba(0,55,112,0.08)]" data-documento>
                <button type="button" class="flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-gray-100" :aria-label="d.es_pdf ? `Abrir PDF ${d.nombre}` : `Ver ${d.tipo_etiqueta}`" @click="ver(d)">
                    <FileText v-if="d.es_pdf || imgRota[d.clave]" :size="28" class="text-kredix-rojo" aria-hidden="true" />
                    <img v-else :src="d.thumb_url" :alt="d.tipo_etiqueta" class="h-full w-full object-cover" @error="imgRota[d.clave] = true" />
                </button>
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium text-kredix-negro">{{ d.tipo_etiqueta }}<span v-if="d.es_pdf" class="ml-1 rounded bg-red-50 px-1 text-xs font-semibold text-kredix-rojo">PDF</span></p>
                    <p class="truncate text-xs text-kredix-gris">{{ d.fecha }}<template v-if="d.subido_por"> · {{ d.subido_por }}</template></p>
                    <p v-if="d.movimiento" class="truncate text-xs text-kredix-gris">{{ d.origen === 'abono' ? 'Abono' : 'Compra' }}: {{ d.movimiento }}</p>
                    <p v-if="d.nota" class="truncate text-xs text-kredix-negro">{{ d.nota }}</p>
                </div>
                <button v-if="d.eliminable" type="button" class="flex min-h-11 min-w-11 shrink-0 items-center justify-center rounded-lg text-kredix-rojo active:bg-red-50" :aria-label="`Quitar ${d.tipo_etiqueta}`" @click="quitar(d)">
                    <Trash2 :size="16" />
                </button>
            </li>
        </ul>

        <ComprobanteLightbox :fotos="lightboxFotos" :indice-inicial="lightboxIndice" @close="cerrarLightbox" />
    </section>
</template>
