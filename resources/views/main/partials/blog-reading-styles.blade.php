<style data-nh-blog-reading-v1>
/* Only included on the published topic page; no editor, catalog or clinical UI changes. */
body.nh-blog-v3 .nh-blog-article-hero {
    background: #eaf1ea;
    color: #193e33;
    padding: clamp(24px, 4vw, 44px) 0 clamp(28px, 4vw, 44px);
    border-bottom: 1px solid #dce5db;
}
body.nh-blog-v3 .nh-blog-article-hero .nh-blog-shell,
body.nh-blog-v3 .nh-blog-detail-grid {
    width: min(1200px, calc(100% - 48px));
    margin-inline: auto;
}
body.nh-blog-v3 .nh-blog-article-hero h1 {
    color: #173c31;
    font-size: clamp(30px, 4.2vw, 49px);
    line-height: 1.16;
    font-weight: 800;
    letter-spacing: -.035em;
    overflow-wrap: anywhere;
    margin: 16px 0 12px;
}
body.nh-blog-v3 .nh-blog-article-hero p {
    font-size: clamp(15px, 1.3vw, 17px);
    color: #496458;
    line-height: 1.65;
}
body.nh-blog-v3 .nh-blog-article-hero__meta { flex-wrap: wrap; gap: 8px 14px; font-size: 13px; }
body.nh-blog-v3 .nh-blog-article-hero .nh-thread-hero-meta { flex-wrap: wrap; gap: 10px 18px; color: #486657; font-size: 13px; }
body.nh-blog-v3 .nh-blog-article-hero .nh-thread-hero-meta a { color: #325d49; text-decoration: none; }
body.nh-blog-v3 .nh-blog-article-hero .nh-thread-hero-meta a:hover { text-decoration: underline; }
body.nh-blog-v3 .nh-blog-detail-grid {
    grid-template-columns: minmax(0, 1fr) 272px;
    gap: clamp(20px, 2.4vw, 32px);
    align-items: start;
    padding-top: 30px;
}
body.nh-blog-v3 .nh-blog-detail-main, body.nh-blog-v3 .nh-blog-detail-aside { min-width: 0; }
body.nh-blog-v3 .nh-blog-article {
    padding: clamp(20px, 3.5vw, 48px);
    border-radius: 20px;
    border: 1px solid #dce5dc;
    background: #fff;
    box-shadow: 0 5px 25px rgba(27,65,48,.035);
    min-width: 0;
}
body.nh-blog-v3 .nh-blog-article .nh-blog-prose {
    max-width: 760px;
    margin-inline: auto;
    color: #263d34;
    font-family: Manrope, 'Segoe UI', sans-serif;
    font-size: clamp(16px, 1.27vw, 18px);
    font-weight: 400;
    line-height: 1.78;
    overflow-wrap: anywhere;
    text-align: start;
}
body.nh-blog-v3 .nh-blog-prose > :first-child { margin-top: 0; }
body.nh-blog-v3 .nh-blog-prose > :last-child { margin-bottom: 0; }
body.nh-blog-v3 .nh-blog-prose p { margin: 0 0 1.15em; }
body.nh-blog-v3 .nh-blog-prose h1,
body.nh-blog-v3 .nh-blog-prose h2,
body.nh-blog-v3 .nh-blog-prose h3,
body.nh-blog-v3 .nh-blog-prose h4 { color: #193e33; line-height: 1.35; margin: 1.55em 0 .6em; font-weight: 800; letter-spacing: -.018em; }
body.nh-blog-v3 .nh-blog-prose h1 { font-size: 1.6em; }
body.nh-blog-v3 .nh-blog-prose h2 { font-size: 1.4em; }
body.nh-blog-v3 .nh-blog-prose h3 { font-size: 1.2em; }
body.nh-blog-v3 .nh-blog-prose h4 { font-size: 1.05em; }
body.nh-blog-v3 .nh-blog-prose ul, body.nh-blog-v3 .nh-blog-prose ol { margin: 0 0 1.15em; padding-inline-start: 1.5em; }
body.nh-blog-v3 .nh-blog-prose li + li { margin-top: .35em; }
body.nh-blog-v3 .nh-blog-prose blockquote { margin: 1.4em 0; padding: 14px 20px; border-left: 3px solid #8ab59a; background: #f3f7f3; color: #405c4b; border-radius: 0 10px 10px 0; }
body.nh-blog-v3 .nh-blog-prose blockquote > :last-child { margin-bottom: 0; }
body.nh-blog-v3 .nh-blog-prose pre { max-width: 100%; overflow-x: auto; font-size: .88em; white-space: pre; }
body.nh-blog-v3 .nh-blog-prose hr { border: 0; border-top: 1px solid #dce5db; margin: 2em 0; }
/* Portrait and landscape photos retain their native proportions. No upscaling or bulky green frame. */
body.nh-blog-v3 .nh-blog-article .nh-blog-article__cover,
body.nh-blog-v3 .nh-blog-prose .nh-blog-inline-image {
    margin: 1.6em auto;
    padding: 0;
    border: 0;
    border-radius: 14px;
    background: transparent;
    overflow: visible;
    text-align: center;
    max-width: 100%;
}
body.nh-blog-v3 .nh-blog-article .nh-blog-article__cover { margin-top: 0; margin-bottom: 30px; }
body.nh-blog-v3 .nh-blog-article .nh-blog-article__cover > img,
body.nh-blog-v3 .nh-blog-prose .nh-blog-inline-image > img {
    display: block;
    margin: 0 auto;
    width: auto;
    height: auto;
    max-width: 100%;
    max-height: min(520px, 68vh);
    aspect-ratio: auto;
    object-fit: contain;
    border-radius: 12px;
    background: transparent;
}
body.nh-blog-v3 .nh-blog-article .nh-blog-article__foot { margin-top: 30px; }
/* Reuse the existing Spatie gallery markup and JS, including keyboard navigation and no-JS fallback. */
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery {
    margin: 30px 0;
    padding: 13px;
    border: 1px solid #e0e7e0;
    border-radius: 16px;
    background: #fff;
    min-width: 0;
    overflow: hidden;
}
body.nh-blog-v3 .nh-blog-prose .nh-blog-inline-carousel { margin: 28px 0 32px; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__head { margin: 0 0 10px; padding: 1px 3px; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__head h2 { font: 700 14px/1.5 Manrope, 'Segoe UI', sans-serif; letter-spacing: 0; color: #415e4f; margin: 0; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__counter { color: #52695a; font-size: 12px; font-variant-numeric: tabular-nums; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__stage { background: #f0f3ef; border-radius: 11px; position: relative; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery.is-ready .nh-blog-gallery__stage { height: clamp(240px, 38vw, 440px); }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery.is-ready .nh-blog-gallery__slide { height: 100%; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__slide { margin: 0; padding: 0; min-width: 0; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__slide > img {
    display: block;
    width: 100%;
    height: auto;
    max-width: 100%;
    max-height: 440px;
    aspect-ratio: auto;
    object-fit: contain;
    border-radius: 0;
    background: transparent;
}
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery.is-ready .nh-blog-gallery__slide > img { height: 100%; max-height: none; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery.is-ready .nh-blog-gallery__slide figcaption { display: none; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__arrow { top: 50%; width: 38px; height: 38px; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__thumbs { gap: 6px; justify-content: center; margin-top: 10px; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__thumb { width: 54px; height: 42px; padding: 2px; border-radius: 7px; }
body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__thumb > img { border-radius: 4px; }
@media (max-width: 980px) {
    body.nh-blog-v3 .nh-blog-detail-grid { grid-template-columns: minmax(0,1fr); max-width: 860px; }
    body.nh-blog-v3 .nh-blog-article-hero .nh-blog-shell { max-width: 860px; }
    body.nh-blog-v3 .nh-blog-detail-aside { position: static; }
}
@media (max-width: 560px) {
    body.nh-blog-v3 .nh-blog-article-hero .nh-blog-shell,
    body.nh-blog-v3 .nh-blog-detail-grid { width: calc(100% - 24px); }
    body.nh-blog-v3 .nh-blog-detail-grid { gap: 14px; padding-top: 16px; }
    body.nh-blog-v3 .nh-blog-article { padding: 19px 16px; border-radius: 14px; }
    body.nh-blog-v3 .nh-blog-article .nh-blog-prose { font-size: 16px; line-height: 1.74; }
    body.nh-blog-v3 .nh-blog-article .nh-blog-article__cover > img,
    body.nh-blog-v3 .nh-blog-prose .nh-blog-inline-image > img { max-height: min(430px, 65vh); border-radius: 9px; }
    body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery { padding: 9px; margin: 22px 0; border-radius: 12px; }
    body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery.is-ready .nh-blog-gallery__stage { height: clamp(180px, 58vw, 320px); }
    body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__arrow { width: 32px; height: 32px; }
    body.nh-blog-v3 .nh-blog-detail-main .nh-blog-gallery__thumb { width: 46px; height: 38px; }
}
</style>
