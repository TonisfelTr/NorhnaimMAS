(() => {
  'use strict';
  function boot() {
    document.querySelectorAll('[data-nh-blog-gallery]').forEach(root => {
      const slides = [...root.querySelectorAll('[data-gallery-slide]')];
      const thumbs = [...root.querySelectorAll('[data-gallery-thumb]')];
      const prev = root.querySelector('[data-gallery-prev]');
      const next = root.querySelector('[data-gallery-next]');
      const counter = root.querySelector('[data-gallery-counter]');
      if (!slides.length) return;
      let active = 0;
      function show(index) {
        active = (index + slides.length) % slides.length;
        slides.forEach((s, i) => { s.hidden = i !== active; });
        thumbs.forEach((t, i) => {
          t.setAttribute('aria-current', i === active ? 'true' : 'false');
          t.setAttribute('aria-label', `Показать изображение ${i + 1} из ${slides.length}`);
        });
        if (counter) counter.textContent = `${active + 1} / ${slides.length}`;
      }
      if (prev) prev.addEventListener('click', () => show(active - 1));
      if (next) next.addEventListener('click', () => show(active + 1));
      thumbs.forEach((button, i) => button.addEventListener('click', () => show(i)));
      root.addEventListener('keydown', e => {
        if (e.key === 'ArrowLeft') { e.preventDefault(); show(active - 1); }
        if (e.key === 'ArrowRight') { e.preventDefault(); show(active + 1); }
      });
      let origin = 0;
      root.querySelector('[data-gallery-stage]')?.addEventListener('touchstart', event => { origin = event.changedTouches[0]?.screenX || 0; }, { passive: true });
      root.querySelector('[data-gallery-stage]')?.addEventListener('touchend', event => {
        const distance = (event.changedTouches[0]?.screenX || 0) - origin;
        if (Math.abs(distance) > 60) show(active + (distance > 0 ? -1 : 1));
      }, { passive: true });
      root.classList.add('is-ready');
      show(0);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
  else boot();
})();
