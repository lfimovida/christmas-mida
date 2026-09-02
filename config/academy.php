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

];
