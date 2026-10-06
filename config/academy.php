<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Academia — video uploads (LF-100061)
    |--------------------------------------------------------------------------
    |
    | App-side cap, in megabytes, for each video file uploaded to an Academia
    | module. The limit actually enforced (and shown to the user) is the
    | minimum of this value and PHP's own upload_max_filesize/post_max_size —
    | see App\Support\UploadLimit. Keep dev environments low (e.g. 64) and
    | production at 2048 (2 GB) once the server-side PHP limits allow it.
    |
    */

    'video_max_upload_mb' => (int) env('ACADEMY_VIDEO_MAX_UPLOAD_MB', 512),

    /*
    |--------------------------------------------------------------------------
    | Academia — auto-send tests (LF-258)
    |--------------------------------------------------------------------------
    |
    | The academy:auto-send-tests command only auto-completes training sessions
    | ('aula') whose end_time falls inside a bounded window ending "now". This
    | lookback (in hours) is the LOWER bound of that window — it prevents the
    | first cron run after a deploy from sweeping the entire historic backlog
    | and blasting a real quiz email for months-old aulas. Keep it small
    | (a couple of days at most); the scheduler runs every few minutes so a
    | short window still catches every session as it ends.
    |
    | ACADEMY_AUTO_SEND_FLOOR (optional, Y-m-d or a full datetime) is a hard
    | absolute floor — set it to the deploy date so nothing before go-live is
    | ever touched, regardless of the lookback.
    |
    */

    'auto_send_lookback_hours' => (int) env('ACADEMY_AUTO_SEND_LOOKBACK_HOURS', 48),

    'auto_send_floor' => env('ACADEMY_AUTO_SEND_FLOOR'),

    /*
    |--------------------------------------------------------------------------
    | Academia → Consultor (LF-100170)
    |--------------------------------------------------------------------------
    |
    | Fraction of a quiz's maximum score that counts as a pass. When a trainee
    | holds a passing attempt for every active module of their profile that
    | has an active quiz, the pre-filled consultant contract is generated and
    | the sign-and-return flow starts. Same 50% default the "trainee reproved"
    | warning (LF-072) already uses.
    |
    */

    'contract_passing_threshold' => (float) env('ACADEMY_CONTRACT_PASSING_THRESHOLD', 0.5),

];
