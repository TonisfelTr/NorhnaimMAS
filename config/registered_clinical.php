<?php

return [
    // Keep disabled in real clinical environments until legacy access is audited.
    'orders_enabled' => env('REGISTERED_CLINICAL_ORDERS_ENABLED', false),
    // A draft is NOT an issued, printable or signed prescription.
    'prescription_drafts_enabled' => env('REGISTERED_PRESCRIPTION_DRAFTS_ENABLED', false),
    // Internal content confirmation only; no legal issuance or signing.
    'prescription_review_enabled' => env('REGISTERED_PRESCRIPTION_REVIEW_ENABLED', false),
    // Internal print control sheet only. Never a prescription for pharmacy dispensing.
    'prescription_print_preview_enabled' => env('REGISTERED_PRESCRIPTION_PRINT_PREVIEW_ENABLED', false),
    // Attestation of already issued paper 107-1/u; never produces a legal prescription.
    'paper_prescription_issue_enabled' => env('REGISTERED_PAPER_PRESCRIPTION_ISSUE_ENABLED', false),
    // Unsigned paper form for physician review and manual signature; disabled until print validation.
    'paper_prescription_form_enabled' => env('REGISTERED_PAPER_PRESCRIPTION_FORM_ENABLED', false),
    // Reference-only selection. Never sends patient identifiers or records.
    'reference_ai_enabled' => env('REGISTERED_PRESCRIPTION_REFERENCE_AI_ENABLED', false),
    // Read-only evidence review; local AI only reorders a fixed checklist.
    'context_review_enabled' => env('REGISTERED_CLINICAL_CONTEXT_REVIEW_ENABLED', false),
    'context_review_ai_enabled' => env('REGISTERED_CLINICAL_CONTEXT_REVIEW_AI_ENABLED', false),
    // Physician-selected medication review; no prescription or automatic suitability determination.
    'medication_review_enabled' => env('REGISTERED_MEDICATION_REVIEW_ENABLED', false),
    'medication_review_ai_enabled' => env('REGISTERED_MEDICATION_REVIEW_AI_ENABLED', false),
    // Read-only unsigned drafts from one completed encounter, no legacy whole-card pipeline.
    'document_drafts_enabled' => env('REGISTERED_VISIT_DOCUMENT_DRAFTS_ENABLED', false),
    // Transitional read-only drafts for existing physicians; never enables old AI.
    'legacy_document_drafts_enabled' => env('LEGACY_VISIT_DOCUMENT_DRAFTS_ENABLED', false),
    // Explicitly selected paragraph text to a verified local deployment, not an autonomous clinical writer.
    'document_drafts_ai_enabled' => env('REGISTERED_VISIT_DOCUMENT_DRAFTS_AI_ENABLED', false),
];
