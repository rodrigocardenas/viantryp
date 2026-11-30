@extends('pages._layout')

@section('title', 'Contacto')
@section('meta_description', 'Ponte en contacto con el equipo de Viantryp por email. Respondemos en menos de 24 horas.')

@section('content')

<!-- HERO -->
<div class="page-hero" style="padding:4.5rem 2rem 4rem;">
  <div class="page-hero-dots"></div>
  <span class="page-hero-label">Empresa · Contacto</span>
  <h1 class="page-hero-title">Hablemos sobre<br><em>tu proyecto</em></h1>
  <p class="page-hero-sub">Nuestro equipo está listo para ayudarte. Cuéntanos qué necesitas y te respondemos en menos de 24 horas.</p>
</div>

<!-- CONTACT GRID -->
<section class="section">
  <div class="container">
    <div class="contact-split">

      <!-- INFO LEFT -->
      <div class="reveal">
        <span class="section-label">Información de contacto</span>
        <h2 class="section-title" style="margin-bottom:1.5rem;">Siempre disponibles<br>para ti</h2>

        <!-- Email card -->
        <div style="display:flex; align-items:flex-start; gap:1rem; margin-bottom:2.5rem;">
          <div style="width:48px; height:48px; border-radius:14px; background:var(--teal-light); display:flex; align-items:center; justify-content:center; color:var(--teal); flex-shrink:0; font-size:1.15rem;">
            <i class="fas fa-envelope"></i>
          </div>
          <div>
            <div style="font-weight:700; color:var(--navy); margin-bottom:0.25rem;">Correo electrónico</div>
            <a href="mailto:hola@viantryp.com" style="color:var(--teal); font-size:0.97rem; font-weight:600;">hola@viantryp.com</a>
            <div style="font-size:0.82rem; color:var(--text-muted); margin-top:0.2rem;">Respondemos en menos de 24 horas hábiles</div>
          </div>
        </div>

        <!-- What can we help -->
        <div style="background:var(--off-white); border-radius:16px; padding:1.5rem; border:1.5px solid var(--mid-gray);">
          <div style="font-weight:700; color:var(--navy); margin-bottom:1rem; font-size:0.9rem;"><i class="fas fa-question-circle" style="color:var(--teal); margin-right:0.5rem;"></i>¿Para qué puedo escribirles?</div>
          <ul class="icon-list">
            <li><i class="fas fa-check"></i>Solicitar una demo personalizada</li>
            <li><i class="fas fa-check"></i>Consultas sobre precios y planes</li>
            <li><i class="fas fa-check"></i>Soporte técnico avanzado</li>
            <li><i class="fas fa-check"></i>Propuestas de partners</li>
            <li><i class="fas fa-check"></i>Consultas de prensa y medios</li>
          </ul>
        </div>

        <!-- Schedule note -->
        <div style="margin-top:1.5rem; display:flex; align-items:center; gap:0.75rem; font-size:0.85rem; color:var(--text-muted);">
          <i class="fas fa-clock" style="color:var(--teal);"></i>
          Horario de atención: Lun–Vie · 9:00 – 18:00 (GMT-5)
        </div>
      </div>

      <!-- FORM RIGHT -->
      <div class="reveal d2">
        <div style="background:var(--white); border-radius:24px; padding:2.5rem; border:1.5px solid var(--mid-gray); box-shadow:0 20px 50px rgba(0,0,0,0.04);">
          <h3 style="font-family:'Inter',sans-serif; font-size:1.25rem; font-weight:800; color:var(--navy); margin-bottom:0.4rem; letter-spacing:-0.02em;">Envíanos un mensaje</h3>
          <p style="font-size:0.88rem; color:var(--text-soft); margin-bottom:2rem;">Completa el formulario y te contactaremos lo antes posible.</p>

          @if(session('success'))
            <div style="background:#dcfce7; color:#15803d; padding:1rem; border-radius:10px; margin-bottom:1.2rem; font-weight:600; font-size:0.9rem;">
              <i class="fas fa-check-circle" style="margin-right:0.5rem;"></i> {{ session('success') }}
            </div>
          @endif

          @if($errors->any())
            <div style="background:#fef2f2; color:#b91c1c; border:1px solid #fecaca; padding:0.9rem 1rem; border-radius:10px; margin-bottom:1.2rem; font-weight:600; font-size:0.86rem;">
              <i class="fas fa-exclamation-triangle" style="margin-right:0.4rem;"></i> {{ $errors->first() }}
            </div>
          @endif

          <form action="{{ route('contact.submit') }}" method="POST" id="contactForm" style="display:flex; flex-direction:column; gap:1.2rem;">
            @csrf
            {{-- Honeypot anti-spam fields --}}
            <div style="position:absolute; left:-9999px; top:-9999px; opacity:0; pointer-events:none; height:0; width:0; overflow:hidden;" aria-hidden="true">
              <input type="text" name="website_hp" value="" tabindex="-1" autocomplete="off">
              <input type="text" name="company_url" value="" tabindex="-1" autocomplete="off">
            </div>
            {{-- Encrypted form timestamp & JS interaction challenge proof --}}
            <input type="hidden" name="_vt_ft" id="_vt_ft_contact" value="{{ $formToken ?? '' }}">
            <input type="hidden" name="_vt_hp" id="_vt_hp_contact" value="">
            <div class="form-row">
              <div>
                <label style="font-size:0.82rem; font-weight:600; color:var(--navy); display:block; margin-bottom:0.4rem;">Nombre *</label>
                <input type="text" name="name" value="{{ old('name') }}" placeholder="Tu nombre" required style="width:100%; padding:0.75rem 1rem; border:1.5px solid var(--mid-gray); border-radius:10px; font-size:0.9rem; font-family:'Inter',sans-serif; outline:none; transition:border-color 0.2s; color:var(--text);" onfocus="this.style.borderColor='var(--teal)'" onblur="this.style.borderColor='var(--mid-gray)'">
              </div>
              <div>
                <label style="font-size:0.82rem; font-weight:600; color:var(--navy); display:block; margin-bottom:0.4rem;">Agencia / Empresa</label>
                <input type="text" name="agency" value="{{ old('agency') }}" placeholder="Nombre de tu agencia" style="width:100%; padding:0.75rem 1rem; border:1.5px solid var(--mid-gray); border-radius:10px; font-size:0.9rem; font-family:'Inter',sans-serif; outline:none; transition:border-color 0.2s; color:var(--text);" onfocus="this.style.borderColor='var(--teal)'" onblur="this.style.borderColor='var(--mid-gray)'">
              </div>
            </div>
            <div>
              <label style="font-size:0.82rem; font-weight:600; color:var(--navy); display:block; margin-bottom:0.4rem;">Email *</label>
              <input type="email" name="email" value="{{ old('email') }}" placeholder="tu@agencia.com" required style="width:100%; padding:0.75rem 1rem; border:1.5px solid var(--mid-gray); border-radius:10px; font-size:0.9rem; font-family:'Inter',sans-serif; outline:none; transition:border-color 0.2s; color:var(--text);" onfocus="this.style.borderColor='var(--teal)'" onblur="this.style.borderColor='var(--mid-gray)'">
            </div>
            <div>
              <label style="font-size:0.82rem; font-weight:600; color:var(--navy); display:block; margin-bottom:0.4rem;">Motivo de contacto</label>
              <select name="reason" style="width:100%; padding:0.75rem 1rem; border:1.5px solid var(--mid-gray); border-radius:10px; font-size:0.9rem; font-family:'Inter',sans-serif; outline:none; color:var(--text); background:white; transition:border-color 0.2s;" onfocus="this.style.borderColor='var(--teal)'" onblur="this.style.borderColor='var(--mid-gray)'">
                <option value="">Selecciona un motivo</option>
                <option @selected(old('reason') === 'Demo personalizada')>Demo personalizada</option>
                <option @selected(old('reason') === 'Consulta sobre precios')>Consulta sobre precios</option>
                <option @selected(old('reason') === 'Soporte técnico')>Soporte técnico</option>
                <option @selected(old('reason') === 'Partners')>Partners</option>
                <option @selected(old('reason') === 'Prensa y medios')>Prensa y medios</option>
                <option @selected(old('reason') === 'Otro')>Otro</option>
              </select>
            </div>
            <div>
              <label style="font-size:0.82rem; font-weight:600; color:var(--navy); display:block; margin-bottom:0.4rem;">Mensaje *</label>
              <textarea name="message" placeholder="Cuéntanos cómo podemos ayudarte..." required rows="5" style="width:100%; padding:0.75rem 1rem; border:1.5px solid var(--mid-gray); border-radius:10px; font-size:0.9rem; font-family:'Inter',sans-serif; outline:none; resize:vertical; transition:border-color 0.2s; color:var(--text);" onfocus="this.style.borderColor='var(--teal)'" onblur="this.style.borderColor='var(--mid-gray)'">{{ old('message') }}</textarea>
            </div>

            {{-- Verificación humana anti-spam --}}
            @if(config('services.turnstile.site_key'))
              <input type="hidden" name="human_verified" id="contact_human_verified" value="">
              <div style="display:flex; justify-content:center;">
                <div class="cf-turnstile"
                     data-sitekey="{{ config('services.turnstile.site_key') }}"
                     data-theme="light"
                     data-callback="onContactTurnstileSuccess"
                     data-expired-callback="onContactTurnstileExpired"></div>
              </div>
              <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
            @else
              <div id="contactHumanBox" onclick="if(event.target.tagName !== 'INPUT') { const cb = document.getElementById('contact_human_verified'); cb.checked = !cb.checked; cb.dispatchEvent(new Event('change')); }" style="display:flex; align-items:center; justify-content:space-between; background:#f8fafc; border:1.5px solid var(--mid-gray); border-radius:10px; padding:0.65rem 1rem; cursor:pointer; user-select:none; transition:border-color 0.2s, background 0.2s;">
                <div style="display:flex; align-items:center; gap:0.65rem;">
                  <input type="checkbox" id="contact_human_verified" name="human_verified" value="1" required onchange="onContactHumanChange(this)" style="width:17px; height:17px; accent-color:var(--teal); cursor:pointer;">
                  <label for="contact_human_verified" onclick="event.stopPropagation()" style="font-size:0.86rem; font-weight:600; color:var(--navy); cursor:pointer;">No soy un robot</label>
                </div>
                <div style="display:flex; align-items:center; gap:0.35rem; font-size:0.75rem; font-weight:700; color:#64748b;">
                  <i class="fas fa-shield-alt" style="color:var(--teal);"></i>
                  <span>Verificación humana</span>
                </div>
              </div>
            @endif

            <button type="submit" class="btn-primary" style="justify-content:center; margin-top:0.4rem; cursor:pointer; border:none;">
              Enviar mensaje
            </button>
          </form>

          <script>
            (function() {
              const proofToken = '{{ isset($formToken) ? substr(hash_hmac("sha256", substr($formToken, -16), csrf_token()), 0, 16) : "" }}';
              function unlockContactProof() {
                const hp = document.getElementById('_vt_hp_contact');
                if (hp && proofToken) hp.value = proofToken;
              }
              window.onContactHumanChange = function(cb) {
                const box = document.getElementById('contactHumanBox');
                if (cb.checked) {
                  unlockContactProof();
                  if (box) {
                    box.style.borderColor = 'var(--teal)';
                    box.style.background = '#f0faf9';
                  }
                } else if (box) {
                  box.style.borderColor = 'var(--mid-gray)';
                  box.style.background = '#f8fafc';
                }
              };
              window.onContactTurnstileSuccess = function() {
                unlockContactProof();
                const hv = document.getElementById('contact_human_verified');
                if (hv) hv.value = '1';
              };
              window.onContactTurnstileExpired = function() {
                const hv = document.getElementById('contact_human_verified');
                if (hv) hv.value = '';
              };
              const form = document.getElementById('contactForm');
              if (form) {
                ['focusin', 'keydown', 'pointerdown', 'touchstart'].forEach(function(evt) {
                  form.addEventListener(evt, unlockContactProof, { once: true, passive: true });
                });
              }
            })();
          </script>
        </div>
      </div>

    </div>
  </div>
</section>

@endsection
