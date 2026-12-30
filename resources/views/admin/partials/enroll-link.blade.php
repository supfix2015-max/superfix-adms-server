{{-- The only form whose request reaches a terminal. It leaves stored fingerprints alone. --}}
<p class="small text-secondary">Fingerprints are enrolled on one page, for new and existing employees. It shows the free fingers and when the terminal is ready, and can send the finger to the branches.</p>
<a class="btn btn-success w-100" href="{{ route('admin.biometrics.enrollment', array_filter(['lookup' => $badge ?? null])) }}">
    <i class="bi bi-fingerprint me-1"></i> {{ isset($badge) ? 'Enroll a finger for '.$badge : 'Enroll & Distribute' }}
</a>
