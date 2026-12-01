<style data-nh-topic-masthead-v1>
/* Published topic header only. Keep the catalog, composer and clinic pages unchanged. */
body.nh-blog-v3 .nh-blog-article-hero.nh-blog-article-hero--masthead {
    background: transparent;
    color: #214638;
    border: 0;
    padding: 22px 0 0;
    flex-shrink: 0;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-blog-shell { min-width: 0; }
.nh-blog-article-hero--masthead .nh-topic-back {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: #345b49;
    text-decoration: none;
    font: 700 14px/1.5 Manrope, 'Segoe UI', sans-serif;
    margin: 0 0 15px 2px;
    min-height: 32px;
    transition: color .15s ease;
}
.nh-blog-article-hero--masthead .nh-topic-back:hover { color: #163f30; text-decoration: underline; text-underline-offset: 3px; }
.nh-blog-article-hero--masthead .nh-topic-back svg { width: 18px; height: 18px; flex: 0 0 18px; }
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead {
    position: relative;
    isolation: isolate;
    overflow: hidden;
    min-width: 0;
    padding: clamp(24px, 3.8vw, 46px) clamp(24px, 4vw, 52px) clamp(20px, 2.8vw, 32px);
    border: 1px solid #285445;
    border-radius: 24px;
    color: #f5faf5;
    font-family: Manrope, 'Segoe UI', sans-serif;
    background: #193e33;
    background-image: radial-gradient(ellipse at 100% 12%, #39705a 0%, transparent 62%), linear-gradient(118deg, #193e33 0%, #214d3d 100%);
    box-shadow: 0 10px 24px rgba(25,62,51,.10);
}
/* Quiet decorative rings, deliberately behind all readable content. */
.nh-blog-article-hero--masthead .nh-topic-masthead::before {
    content: '';
    position: absolute;
    z-index: -1;
    pointer-events: none;
    width: 310px;
    height: 310px;
    border: 1px solid rgba(214,239,213,.13);
    border-radius: 50%;
    top: -160px;
    right: -48px;
    box-shadow: 0 0 0 32px rgba(214,239,213,.035), 0 0 0 66px rgba(214,239,213,.025), 0 0 0 100px rgba(214,239,213,.02);
}
.nh-blog-article-hero--masthead .nh-topic-masthead__top {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px 14px;
    min-width: 0;
}
.nh-blog-article-hero--masthead .nh-topic-masthead__label {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    color: #d3ebda;
    font-size: 11px;
    font-weight: 800;
    letter-spacing: .12em;
    line-height: 1.6;
    text-transform: uppercase;
}
.nh-blog-article-hero--masthead .nh-topic-masthead__dot { display: block; width: 7px; height: 7px; flex: 0 0 7px; background: #a7d6af; border-radius: 50%; }
.nh-blog-article-hero--masthead .nh-topic-masthead__category {
    display: inline-block;
    padding: 4px 11px;
    border: 1px solid rgba(210,234,217,.3);
    border-radius: 100px;
    background: rgba(230,245,233,.09);
    color: #ecf8ee;
    font-size: 12px;
    line-height: 1.5;
    font-weight: 700;
    overflow-wrap: anywhere;
    max-width: 100%;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead h1 {
    margin: 17px 0 10px;
    max-width: 950px;
    color: #fff;
    font-size: clamp(29px, 4vw, 56px);
    font-weight: 800;
    line-height: 1.13;
    letter-spacing: -.038em;
    overflow-wrap: anywhere;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead .nh-topic-masthead__description {
    max-width: 880px;
    color: #d5e7db;
    font-size: clamp(15px, 1.4vw, 18px);
    line-height: 1.6;
    font-weight: 400;
    margin: 0;
    overflow-wrap: anywhere;
}
.nh-blog-article-hero--masthead .nh-topic-masthead__description:empty { display: none; }
.nh-blog-article-hero--masthead .nh-topic-masthead__bottom {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 16px 24px;
    min-width: 0;
    border-top: 1px solid rgba(221,241,222,.2);
    margin-top: 25px;
    padding-top: 19px;
}
.nh-blog-article-hero--masthead .nh-topic-masthead__author { display: flex; align-items: center; gap: 11px; min-width: 0; max-width: 100%; }
.nh-blog-article-hero--masthead .nh-topic-masthead__avatar {
    display: grid;
    place-items: center;
    flex: 0 0 42px;
    width: 42px;
    height: 42px;
    border-radius: 50%;
    background: #dcece0;
    color: #295442;
}
.nh-blog-article-hero--masthead .nh-topic-masthead__avatar svg { width: 23px; height: 23px; }
.nh-blog-article-hero--masthead .nh-topic-masthead__identity { display: grid; gap: 2px; min-width: 0; }
.nh-blog-article-hero--masthead .nh-topic-masthead__username { color: #fff; font-size: 14px; font-weight: 800; line-height: 1.4; overflow-wrap: anywhere; }
.nh-blog-article-hero--masthead .nh-topic-masthead__date { color: #c3d9ca; font-size: 12px; line-height: 1.5; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
.nh-blog-article-hero--masthead .nh-topic-masthead__stats { display: flex; gap: 8px; flex-wrap: wrap; min-width: 0; max-width: 100%; }
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead a.nh-topic-masthead__stat {
    display: inline-flex;
    align-items: center;
    justify-content: flex-start;
    gap: 8px;
    min-height: 40px;
    max-width: 100%;
    border-radius: 10px;
    border: 1px solid rgba(221,241,222,.25);
    background: rgba(235,248,237,.065);
    color: #f2f8f2;
    padding: 8px 13px;
    font: 650 13px/1.4 Manrope, 'Segoe UI', sans-serif;
    text-decoration: none;
    transition: background .15s ease, border-color .15s ease;
    overflow-wrap: anywhere;
}
.nh-blog-article-hero--masthead .nh-topic-masthead__stat svg { width: 18px; height: 18px; flex: 0 0 18px; }
.nh-blog-article-hero--masthead .nh-topic-masthead__stat--rating svg { color: #f0cb83; }
.nh-blog-article-hero--masthead .nh-topic-masthead__count { color: #cce5d2; font-weight: 800; font-variant-numeric: tabular-nums; }
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead a.nh-topic-masthead__stat:hover { color: #fff; background: rgba(235,248,237,.16); border-color: rgba(221,241,222,.5); }
.nh-blog-article-hero--masthead .nh-topic-masthead a:focus-visible { outline: 2px solid #f0cb83; outline-offset: 3px; }
.nh-blog-article-hero--masthead .nh-topic-back:focus-visible { outline: 2px solid #3e7758; outline-offset: 4px; border-radius: 3px; }
@media (max-width: 620px) {
    body.nh-blog-v3 .nh-blog-article-hero.nh-blog-article-hero--masthead { padding-top: 12px; }
    .nh-blog-article-hero--masthead .nh-topic-back { margin-bottom: 10px; }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead { padding: 23px 20px 20px; border-radius: 17px; }
    .nh-blog-article-hero--masthead .nh-topic-masthead::before { width: 190px; height: 190px; top: -116px; right: -44px; }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead h1 { font-size: clamp(28px, 7.3vw, 39px); margin: 15px 0 9px; }
    .nh-blog-article-hero--masthead .nh-topic-masthead__bottom { margin-top: 21px; padding-top: 16px; gap: 14px; }
    .nh-blog-article-hero--masthead .nh-topic-masthead__stats { width: 100%; }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead a.nh-topic-masthead__stat { min-height: 44px; padding-inline: 10px; font-size: 12px; flex: 1 1 auto; }
}
@media (prefers-reduced-motion: reduce) {
    .nh-blog-article-hero--masthead a { transition: none !important; }
}

/* v5.1 — full-bleed colour, centered shell with left-aligned text. */
body.nh-blog-v3 .nh-blog-article-hero.nh-blog-article-hero--masthead {
    --nh-topic-shell: 1200px;
    --nh-topic-gutter: 24px;
    box-sizing: border-box;
    width: 100%;
    max-width: none;
    padding: 18px 0 0;
    margin-inline: 0;
}
body.nh-blog-v3 .nh-blog-article-hero.nh-blog-article-hero--masthead > .nh-blog-shell {
    box-sizing: border-box;
    width: 100%;
    max-width: none;
    margin-inline: 0;
    padding-inline: 0;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-back {
    margin-inline-start: max(var(--nh-topic-gutter), calc((100% - var(--nh-topic-shell)) / 2));
    margin-bottom: 12px;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead {
    box-sizing: border-box;
    width: 100%;
    max-width: none;
    margin-inline: 0;
    padding: clamp(32px, 3.2vw, 48px) max(var(--nh-topic-gutter), calc((100% - var(--nh-topic-shell)) / 2)) clamp(24px, 2.4vw, 34px);
    border-inline: 0;
    border-radius: 0;
    box-shadow: none;
    text-align: start;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead__top {
    justify-content: flex-start;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead h1 {
    max-width: 1000px;
    margin: 15px 0 10px;
    text-align: start;
    font-size: clamp(30px, 3.6vw, 54px);
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead .nh-topic-masthead__description {
    max-width: 820px;
    margin-inline: 0;
    text-align: start;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead__bottom {
    max-width: none;
    margin: 24px 0 0;
    padding-top: 17px;
    justify-content: space-between;
    text-align: start;
}
body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead__stats {
    justify-content: flex-start;
}
/* Restore the reading-style v1 grid instead of stretching the white cards. */
body.nh-blog-v3 .nh-blog-shell.nh-blog-detail-grid {
    box-sizing: border-box;
    width: min(1200px, calc(100% - 48px));
    max-width: 1200px;
    margin-inline: auto;
    grid-template-columns: minmax(0, 1fr) 272px;
    gap: clamp(20px, 2.4vw, 32px);
    align-items: start;
    padding-top: 30px;
}
body.nh-blog-v3 .nh-blog-detail-grid .nh-blog-article .nh-blog-prose {
    max-width: 760px;
    margin-inline: auto;
}
@media (max-width: 980px) {
    body.nh-blog-v3 .nh-blog-article-hero.nh-blog-article-hero--masthead { --nh-topic-shell: 860px; }
    body.nh-blog-v3 .nh-blog-shell.nh-blog-detail-grid {
        max-width: 860px;
        grid-template-columns: minmax(0, 1fr);
    }
}
@media (max-width: 680px) {
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead__bottom {
        justify-content: flex-start;
        gap: 14px;
    }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead__stats { width: 100%; }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead a.nh-topic-masthead__stat { flex: 0 1 auto; }
}
@media (max-width: 620px) {
    body.nh-blog-v3 .nh-blog-article-hero.nh-blog-article-hero--masthead {
        --nh-topic-gutter: 12px;
        padding-top: 10px;
    }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead { padding: 24px var(--nh-topic-gutter) 23px; }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead h1 { font-size: clamp(28px, 7.3vw, 39px); }
    body.nh-blog-v3 .nh-blog-article-hero--masthead .nh-topic-masthead__bottom { margin-top: 20px; padding-top: 15px; }
    body.nh-blog-v3 .nh-blog-shell.nh-blog-detail-grid { width: calc(100% - 24px); padding-top: 16px; gap: 14px; }
}
</style>
