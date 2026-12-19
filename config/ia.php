<?php

return [
    // Interruptor general: apagado no se encola ningún job de IA.
    'activa' => (bool) env('IA_ACTIVA', false),
    'base_url' => env('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1'),
    'api_key' => env('NVIDIA_API_KEY'),
    'modelo_texto' => env('NVIDIA_MODELO_TEXTO'),
    'timeout' => (int) env('NVIDIA_TIMEOUT', 30),

    // Lectura de comprobantes de abono (modal de Clientes/Show): interruptor PROPIO, independiente de IA_ACTIVA.
    // Apagado, el endpoint responde {disponible:false} sin llamar a NVIDIA y el modal sigue manual.
    'ocr_comprobantes' => (bool) env('IA_OCR_COMPROBANTES', false),
    'modelo_vision' => env('NVIDIA_MODELO_VISION', 'meta/llama-3.2-11b-vision-instruct'),
    // la vision tarda mas que el texto: 60 s, igual que ActivoPOS (label-vision.ts)
    'timeout_vision' => (int) env('NVIDIA_TIMEOUT_VISION', 60),
];
