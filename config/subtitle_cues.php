<?php

return [
    'rules' => [
        'max_duration_ms' => (int) env('SUBTITLE_CUE_MAX_DURATION_MS', 7000),
        'min_duration_ms' => (int) env('SUBTITLE_CUE_MIN_DURATION_MS', 830),
        'max_line_chars' => (int) env('SUBTITLE_CUE_MAX_LINE_CHARS', 42),
        'max_lines' => (int) env('SUBTITLE_CUE_MAX_LINES', 2),
        'max_reading_cps' => (int) env('SUBTITLE_CUE_MAX_READING_CPS', 20),
        'pause_ms' => (int) env('SUBTITLE_CUE_PAUSE_MS', 650),
    ],
];
