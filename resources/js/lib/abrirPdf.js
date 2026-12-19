// Abrir un PDF guardado (comprobante, documento del expediente). Leccion del CLAUDE.md (iOS):
// - PWA standalone (icono en pantalla de inicio): no hay barra de Safari -> Web Share nivel 2 con el archivo
//   (iOS 15+), asi aparece la hoja nativa para ver/compartir/guardar.
// - Safari normal, Android y escritorio: pestaña nueva; el navegador muestra su propio visor.
// Si compartir falla o la persona lo cancela, no se hace nada mas (cancelar no es un error).
export function esPwaStandalone() {
    return window.matchMedia?.('(display-mode: standalone)').matches || window.navigator.standalone === true;
}

export async function abrirPdf(url, nombre = 'documento.pdf') {
    if (esPwaStandalone() && navigator.canShare) {
        try {
            const respuesta = await fetch(url, { credentials: 'same-origin' });
            const archivo = new File([await respuesta.blob()], nombre, { type: 'application/pdf' });
            if (navigator.canShare({ files: [archivo] })) {
                await navigator.share({ files: [archivo], title: nombre });
                return;
            }
        } catch (e) {
            if (e?.name === 'AbortError') return;
        }
    }
    window.open(url, '_blank', 'noopener');
}
