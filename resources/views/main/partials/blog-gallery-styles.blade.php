<style data-nh-blog-gallery-style>
/* Separate cover + responsive inline gallery in the topic page. */
.nh-blog-gallery{margin:28px 0 32px;padding:17px;border-radius:20px;border:1px solid #dce8df;background:#f6faf5}
.nh-blog-gallery__head{display:flex;justify-content:space-between;align-items:center;gap:14px;flex-wrap:wrap;margin-bottom:12px}
.nh-blog-gallery__head h2{color:#1b4936;font:800 clamp(18px,2.4vw,23px)/1.3 Manrope,Arial,sans-serif;margin:0}
.nh-blog-gallery__counter{font-size:13px;font-weight:700;color:#5a7966}
.nh-blog-gallery__stage{position:relative;overflow:hidden;border-radius:15px;background:#dce9df}
.nh-blog-gallery__slide{margin:0;min-width:0}
.nh-blog-gallery.is-ready .nh-blog-gallery__slide[hidden]{display:none!important}
.nh-blog-gallery__slide img{display:block;width:100%;height:auto;max-height:520px;aspect-ratio:16/9;object-fit:contain;object-position:center;background:#e8f0e7}
.nh-blog-gallery__slide figcaption{padding:10px 12px;color:#516c5c;font-size:12px;text-align:center}
.nh-blog-gallery__arrow{position:absolute;top:44%;transform:translateY(-50%);z-index:2;display:grid;place-items:center;width:40px;height:40px;border:1px solid rgba(255,255,255,.7);border-radius:50%;background:rgba(255,255,255,.94);color:#1e563b;cursor:pointer;box-shadow:0 3px 14px rgba(0,0,0,.12)}
.nh-blog-gallery__arrow:hover{background:#e5f5e8}.nh-blog-gallery__arrow:focus-visible{outline:3px solid #26804f;outline-offset:3px}
.nh-blog-gallery__arrow--prev{left:10px}.nh-blog-gallery__arrow--next{right:10px}
.nh-blog-gallery__thumbs{display:flex;flex-wrap:wrap;justify-content:center;gap:8px;margin-top:12px}
.nh-blog-gallery__thumb{border:2px solid transparent;border-radius:10px;background:#fff;padding:3px;width:62px;height:48px;cursor:pointer;overflow:hidden}
.nh-blog-gallery__thumb[aria-current=true]{border-color:#1d6b46}.nh-blog-gallery__thumb:focus-visible{outline:3px solid #26804f;outline-offset:3px}
.nh-blog-gallery__thumb img{width:100%;height:100%;object-fit:cover;border-radius:6px}
.nh-blog-gallery:not(.is-ready) .nh-blog-gallery__arrow,.nh-blog-gallery:not(.is-ready) .nh-blog-gallery__thumbs{display:none}
@media(max-width:620px){.nh-blog-gallery{margin:18px 0;padding:10px;border-radius:13px}.nh-blog-gallery__slide img{max-height:320px}.nh-blog-gallery__arrow{width:34px;height:34px}.nh-blog-gallery__thumb{width:48px;height:40px}}
</style>
