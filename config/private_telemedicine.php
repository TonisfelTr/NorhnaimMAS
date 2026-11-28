<?php

return [
    // Technical pilot only; no official medical documents or treatment.
    'booking_enabled' => env('PRIVATE_TELEMEDICINE_BOOKING_ENABLED', false),
    'video_enabled' => env('PRIVATE_TELEMEDICINE_VIDEO_ENABLED', false),
    'protocol_enabled' => env('PRIVATE_TELEMEDICINE_PROTOCOL_ENABLED', false),
    // Set only after the actual signaling server is verified to enforce the signed gate.
    'webrtc_gate_verified' => env('PRIVATE_TELEMEDICINE_WEBRTC_GATE_VERIFIED', false),
];
