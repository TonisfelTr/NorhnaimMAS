@extends('layouts.welcome')
@section('title', $topic ? 'Редактировать тему' : 'Создать тему')
@section('body_class', 'nh-public-page nh-blog-page nh-blog-v3 nh-blog-composer-page')
@section('assets')
    <link rel="stylesheet" href="{{ asset('assets/css/norhnaim-blog.css') }}">
    <link rel="stylesheet" href="{{ asset('assets/css/norhnaim-blog-composer.css') }}">
    <script defer src="{{ asset('assets/js/norhnaim-blog-editor.js') }}?v=5-security"></script>
    <script defer src="{{ asset('assets/js/nh-blog-cover.js') }}?v=5-security"></script>
    <script defer src="{{ asset('assets/js/nh-blog-gallery-editor.js') }}?v=5-security"></script>
    <script defer src="{{ asset('assets/js/nh-blog-inline-editor.js') }}?v=5-security"></script>
@endsection

@section('page_header')
    <header class="nh-composer-hero">
        <div class="nh-composer-shell nh-composer-hero__inside">
            <div>
                <a class="nh-composer-back" href="{{ $topic ? route('main.blog.topic', $topic->id) : route('main.blog') }}">
                    <i class="bi bi-arrow-left" aria-hidden="true"></i> Все темы и обсуждения
                </a>
                <div class="nh-composer-eyebrow"><i class="bi bi-pencil-square" aria-hidden="true"></i> {{ $topic ? 'Редактирование публикации' : 'НОРХНЕЙМ · СООБЩЕСТВО' }}</div>
                <h1>{{ $topic ? 'Редактировать тему' : 'Новая публикация' }}</h1>
                <p>Задайте вопрос, поделитесь наблюдением или расскажите о своём опыте. Оформите мысль так, чтобы её было удобно читать.</p>
            </div>
            <div class="nh-composer-hero__side" aria-hidden="true">
                <span class="nh-composer-hero__mark"><i class="bi bi-chat-square-quote"></i></span>
                <strong>Разговор по делу</strong>
                <small>Ваш опыт может помочь коллегам.</small>
            </div>
        </div>
    </header>
@endsection

@section('main')
    <style data-nh-composer-v3>
/* Norhnaim composer v3, scoped. Placed after legacy assets to avoid layout collisions. */
body.nh-blog-composer-page {background:#f5f6f2;color:#193e35;font-family:Manrope,'Segoe UI',sans-serif;}
body.nh-blog-composer-page > header.nh-composer-hero {
  display:block!important;position:relative!important;flex:0 0 auto!important;min-height:0!important;
  padding:34px 0 38px!important;margin:0!important;overflow:hidden!important;
  background:linear-gradient(112deg,#eef3e9 0%,#f8f8f3 60%,#e0ece1 100%)!important;
  color:#183e33!important;border:0!important;border-bottom:1px solid #dce5d8!important;
  opacity:1!important;visibility:visible!important;
}
body.nh-blog-composer-page > header.nh-composer-hero::before {
  content:'';position:absolute;inset:auto -12% -110px auto;width:520px;height:340px;pointer-events:none;
  border:50px solid rgba(59,127,83,.045);border-radius:100%;transform:rotate(-20deg);
}
body.nh-blog-composer-page > header.nh-composer-hero::after {border-color:rgba(48,103,71,.12);right:-250px;top:-350px;}
body.nh-blog-composer-page .nh-composer-shell {width:min(1240px,calc(100% - 48px));margin-left:auto;margin-right:auto;}
body.nh-blog-composer-page .nh-composer-hero__inside {position:relative;display:flex;align-items:center;justify-content:space-between;gap:40px;z-index:1;}
body.nh-blog-composer-page .nh-composer-hero__inside > div:first-child {max-width:760px;min-width:0;}
body.nh-blog-composer-page .nh-composer-back {color:#35654d!important;font-size:13px;font-weight:700;margin-bottom:19px;}
body.nh-blog-composer-page .nh-composer-back:hover {color:#143f2d!important;text-decoration:underline;}
body.nh-blog-composer-page .nh-composer-hero .nh-composer-eyebrow {color:#487d61!important;font-size:12px;letter-spacing:.13em;}
body.nh-blog-composer-page .nh-composer-hero h1 {color:#123d2e!important;font-family:Manrope,'Segoe UI',sans-serif!important;font-size:clamp(34px,3.8vw,52px)!important;font-style:normal!important;font-weight:800!important;line-height:1.16!important;letter-spacing:-.048em!important;margin:11px 0 11px!important;text-shadow:none!important;opacity:1!important;}
body.nh-blog-composer-page .nh-composer-hero p {color:#527264!important;font-size:16px!important;font-weight:500;line-height:1.7;max-width:670px;}
body.nh-blog-composer-page .nh-composer-hero__side {background:rgba(255,255,255,.77);border:1px solid #d2e2d3;border-radius:20px;box-shadow:0 14px 40px rgba(27,65,41,.05);padding:17px 20px;grid-template-columns:52px minmax(0,200px);max-width:350px;}
body.nh-blog-composer-page .nh-composer-hero__mark {background:#e3f0e2;color:#246246;width:46px;height:46px;border-radius:14px;font-size:23px;}
body.nh-blog-composer-page .nh-composer-hero__side strong {color:#1e513d;font-size:14px;font-weight:800;}
body.nh-blog-composer-page .nh-composer-hero__side small {color:#678776;font-size:12px;line-height:1.55;}
body.nh-blog-composer-page .nh-composer-wrap {padding-top:25px;padding-bottom:70px;}
body.nh-blog-composer-page .nh-composer-grid {display:grid;grid-template-columns:minmax(0,1fr) 320px;gap:21px;align-items:start;}
body.nh-blog-composer-page .nh-composer-main {min-width:0;}
body.nh-blog-composer-page .nh-composer-paper {padding:30px 34px 34px;border-radius:20px;border:1px solid #dbe5d9;box-shadow:0 12px 35px rgba(34,63,45,.04);}
body.nh-blog-composer-page .nh-composer-paper__heading {margin-bottom:26px;padding-bottom:16px;border-bottom:1px solid #e6ede5;}
body.nh-blog-composer-page .nh-composer-step {color:#5d8e72;font-size:12px;font-weight:800;letter-spacing:.09em;}
body.nh-blog-composer-page .nh-composer-paper__sub {font-size:13px;color:#7a9382;}
body.nh-blog-composer-page .nh-composer-field {gap:9px;margin-bottom:24px;}
body.nh-blog-composer-page .nh-composer-field label {font-size:15px;line-height:1.45;font-weight:800;color:#214a38;letter-spacing:-.015em;}
body.nh-blog-composer-page .nh-composer-field input,
body.nh-blog-composer-page .nh-composer-field textarea,
body.nh-blog-composer-page .nh-composer-field select {font-size:16px;min-height:51px;border-radius:12px;border:1px solid #d5e0d4;background:#fff;color:#203e31;padding:13px 15px;}
body.nh-blog-composer-page .nh-composer-field input::placeholder,
body.nh-blog-composer-page .nh-composer-field textarea::placeholder {color:#8a9e91;opacity:1;}
body.nh-blog-composer-page .nh-composer-field input:focus,
body.nh-blog-composer-page .nh-composer-field textarea:focus,
body.nh-blog-composer-page .nh-composer-field select:focus {border-color:#3c8a60;box-shadow:0 0 0 3px rgba(89,167,108,.14);outline:0;}
body.nh-blog-composer-page .nh-composer-field__info,body.nh-blog-composer-page .nh-composer-field__info small {font-size:12px;color:#718d7e;}
body.nh-blog-composer-page #blog-description {min-height:94px;height:94px;}
body.nh-blog-composer-page .nh-composer-mini-help {font-size:12px;color:#678474;}
body.nh-blog-composer-page .nh-composer-editor-frame {border:1px solid #ceddcd;border-radius:14px;box-shadow:0 4px 20px rgba(31,74,46,.04);}
body.nh-blog-composer-page .nh-composer-toolbar {display:flex;flex-wrap:wrap;gap:7px;overflow-x:visible;padding:11px 13px;background:#f3f7f1;border-bottom:1px solid #dfe9de;}
body.nh-blog-composer-page .nh-composer-toolbar__group {display:flex;gap:3px;padding-right:9px;border-color:#d5e2d4;align-items:center;}
body.nh-blog-composer-page .nh-composer-toolbar__group--last {margin-left:auto;padding-right:0;}
body.nh-blog-composer-page .nh-composer-toolbar button {display:inline-flex;justify-content:center;align-items:center;width:37px;height:36px;border:1px solid transparent;border-radius:9px;color:#294c3a;font-size:15px;font-weight:800;}
body.nh-blog-composer-page .nh-composer-toolbar button:hover,
body.nh-blog-composer-page .nh-composer-toolbar button:focus-visible {border-color:#bbd4c0;background:#e4efe3;color:#144c30;}
body.nh-blog-composer-page .nh-composer-editor-tabs {padding:8px 15px;gap:9px;}
body.nh-blog-composer-page .nh-composer-editor-tabs>button {font-size:13px;font-weight:700;}
body.nh-blog-composer-page .nh-composer-editor-tabs>button.is-active {background:#dfeddf;color:#1c613f;}
body.nh-blog-composer-page .nh-composer-editor-tabs__hint {font-size:12px;color:#6b9076;}
body.nh-blog-composer-page .nh-composer-field textarea#blog-content {font-family:Manrope,'Segoe UI',sans-serif;min-height:350px;height:400px;font-size:16px;line-height:1.9;padding:24px 23px;color:#183d30;}
body.nh-blog-composer-page .nh-composer-preview {min-height:400px;padding:24px;font-size:16px;}
body.nh-blog-composer-page .nh-composer-editor-foot {font-size:12px;padding:12px 16px;}
body.nh-blog-composer-page .nh-composer-safety {color:#5a8067;font-size:12px;background:#f1f7ef;border:1px solid #e0ece0;border-radius:10px;padding:11px 13px;margin-top:8px;display:block;}
body.nh-blog-composer-page .nh-composer-sidebar {gap:13px;top:20px;}
body.nh-blog-composer-page .nh-composer-side-card {padding:24px;border-radius:19px;box-shadow:0 10px 24px rgba(34,63,45,.025);}
body.nh-blog-composer-page .nh-composer-side-card h2 {font-size:21px;line-height:1.35;letter-spacing:-.03em;color:#1c4c37;margin:0 0 20px;}
body.nh-blog-composer-page .nh-composer-side-card__heading {padding-bottom:14px;margin-bottom:20px;}
body.nh-blog-composer-page .nh-composer-side-card__divider {margin:20px 0 17px;}
body.nh-blog-composer-page .nh-composer-side-card .nh-composer-field small {font-size:12px;line-height:1.6;}
body.nh-blog-composer-page .nh-composer-side-card__hint {font-size:12px;color:#617d6b;margin:8px 0 12px;}
body.nh-blog-composer-page .nh-composer-template-list button {font-size:13px;min-height:44px;background:#f6faf5;border-radius:11px;color:#285940;padding:11px 12px;}
body.nh-blog-composer-page .nh-composer-side-card--preview {display:block;background:#f8faf5;padding:0;overflow:hidden;}
body.nh-blog-composer-page .nh-composer-side-card--preview > summary {display:flex;align-items:center;gap:9px;color:#295a40;font-size:14px;font-weight:800;padding:17px 20px;cursor:pointer;list-style:none;}
body.nh-blog-composer-page .nh-composer-side-card--preview > summary::-webkit-details-marker{display:none;}
body.nh-blog-composer-page .nh-composer-side-card--preview > summary i:last-child{margin-left:auto;font-size:14px;transform:rotate(0);transition:transform .15s;}
body.nh-blog-composer-page .nh-composer-side-card--preview[open] > summary i:last-child{transform:rotate(180deg);}
body.nh-blog-composer-page .nh-composer-side-card--preview > div {border-top:1px solid #e4ede3;padding:4px 20px 19px;}
body.nh-blog-composer-page .nh-composer-side-card--preview h3 {font-size:19px;}
body.nh-blog-composer-page .nh-composer-mini-note {display:flex;gap:10px;align-items:flex-start;color:#6b8876;font-size:12px;line-height:1.65;padding:10px 12px 0;}
body.nh-blog-composer-page .nh-composer-mini-note i{color:#548f68;font-size:17px;}
body.nh-blog-composer-page .nh-composer-bottom-actions {background:#fff;border:1px solid #dbe7db;box-shadow:0 12px 30px rgba(34,63,45,.03);padding:17px 21px;border-radius:17px;margin-top:15px;gap:12px;}
body.nh-blog-composer-page .nh-composer-save-state {font-size:12px;color:#667e6d;}
body.nh-blog-composer-page .nh-composer-action {font-size:14px;min-height:46px;font-weight:800;padding:11px 17px;}
body.nh-blog-composer-page .nh-composer-action--primary {background:#245d40;color:#fff;box-shadow:0 8px 18px rgba(31,90,58,.12);}
body.nh-blog-composer-page .nh-composer-action--primary:hover {background:#194e34;}
body.nh-blog-composer-page .nh-composer-action--secondary{background:#eff6ed;border-color:#cfdfcf;}
@media (max-width:1050px){body.nh-blog-composer-page .nh-composer-grid{grid-template-columns:minmax(0,1fr) 290px;gap:15px;}body.nh-blog-composer-page .nh-composer-hero__side{display:none;}}
@media (max-width:900px){
  body.nh-blog-composer-page .nh-composer-grid{display:flex;flex-direction:column;}
  body.nh-blog-composer-page .nh-composer-main, body.nh-blog-composer-page .nh-composer-sidebar{display:contents;}
  body.nh-blog-composer-page .nh-composer-paper{order:2;width:100%;}
  body.nh-blog-composer-page .nh-composer-sidebar>.nh-composer-side-card:first-child{order:1;width:100%;}
  body.nh-blog-composer-page .nh-composer-bottom-actions{order:3;width:100%;margin-top:0;}
  body.nh-blog-composer-page .nh-composer-sidebar>.nh-composer-side-card:nth-child(2){order:4;width:100%;}
  body.nh-blog-composer-page .nh-composer-sidebar>.nh-composer-mini-note{order:5;width:100%;}
}
@media (max-width:640px){
  body.nh-blog-composer-page .nh-composer-shell{width:calc(100% - 28px);}
  body.nh-blog-composer-page > header.nh-composer-hero{padding:24px 0 26px!important;}
  body.nh-blog-composer-page .nh-composer-back{font-size:12px;margin-bottom:13px;}
  body.nh-blog-composer-page .nh-composer-hero h1{font-size:33px!important;}
  body.nh-blog-composer-page .nh-composer-hero p{font-size:14px!important;line-height:1.6;}
  body.nh-blog-composer-page .nh-composer-wrap{padding-top:16px;}
  body.nh-blog-composer-page .nh-composer-paper{padding:19px 16px;}
  body.nh-blog-composer-page .nh-composer-side-card{padding:19px;}
  body.nh-blog-composer-page .nh-composer-paper__sub{display:none;}
  body.nh-blog-composer-page .nh-composer-label-row{align-items:flex-start;flex-direction:column;}
  body.nh-blog-composer-page .nh-composer-field label{font-size:15px;}
  body.nh-blog-composer-page .nh-composer-field input,body.nh-blog-composer-page .nh-composer-field select,body.nh-blog-composer-page .nh-composer-field textarea{font-size:16px;}
  body.nh-blog-composer-page .nh-composer-toolbar{flex-wrap:nowrap;overflow-x:auto;gap:4px;padding:8px;}
  body.nh-blog-composer-page .nh-composer-editor-tabs__hint{display:none;}
  body.nh-blog-composer-page .nh-composer-field textarea#blog-content{min-height:320px;height:340px;padding:17px;}
  body.nh-blog-composer-page .nh-composer-bottom-actions{padding:16px;}
  body.nh-blog-composer-page .nh-composer-bottom-actions__buttons{display:grid;grid-template-columns:1fr 1fr;width:100%;}
  body.nh-blog-composer-page .nh-composer-bottom-actions__buttons>.nh-composer-action:last-child{grid-column:1/-1;}
  body.nh-blog-composer-page .nh-composer-editor-foot{flex-direction:column;align-items:flex-start;}
}


/* nh-blog-spatie-cover-v1 */
body.nh-blog-composer-page .nh-composer-cover{display:grid;gap:12px;padding:4px 0 2px;color:#24543f}
body.nh-blog-composer-page .nh-composer-cover__title{font-weight:800;font-size:15px;color:#1c4c37;display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0}
body.nh-blog-composer-page .nh-composer-cover__title span{font-size:12px;font-weight:600;color:#789181}
body.nh-blog-composer-page .nh-composer-cover__drop{cursor:pointer;position:relative;display:grid;justify-items:center;gap:7px;padding:21px 14px;border:2px dashed #b6d2bb;border-radius:16px;background:#f4f9f4;text-align:center;transition:background .15s,border-color .15s}
body.nh-blog-composer-page .nh-composer-cover__drop:hover,body.nh-blog-composer-page .nh-composer-cover__drop:focus-within,body.nh-blog-composer-page .nh-composer-cover__drop.is-dragging{border-color:#277a50;background:#e8f4e9}
body.nh-blog-composer-page .nh-composer-cover__drop input[type=file]{position:absolute;width:1px;height:1px;opacity:0;overflow:hidden}
body.nh-blog-composer-page .nh-composer-cover__drop strong{font-size:14px;color:#1b5137}
body.nh-blog-composer-page .nh-composer-cover__drop span:not(.nh-composer-cover__icon){font-size:12px;color:#597665}
body.nh-blog-composer-page .nh-composer-cover__icon{display:grid;place-items:center;width:42px;height:42px;background:#e0eee2;color:#17643e;border-radius:12px;font-size:21px}
body.nh-blog-composer-page .nh-composer-cover__preview{border-radius:14px;overflow:hidden;position:relative;background:#edf3ed;border:1px solid #d9e7d8}
body.nh-blog-composer-page .nh-composer-cover__preview img{display:block;width:100%;height:165px;object-fit:cover}
body.nh-blog-composer-page .nh-composer-cover__remove{position:absolute;bottom:9px;right:9px;display:inline-flex;align-items:center;gap:7px;border:1px solid #d9e6d9;border-radius:10px;padding:9px 11px;background:#fff;color:#8b3434;font-size:12px;font-weight:800;cursor:pointer}
body.nh-blog-composer-page .nh-composer-cover__remove:hover{background:#fff0f0}
body.nh-blog-composer-page [data-blog-cover-preview][hidden]{display:none!important}
body.nh-blog-composer-page [data-blog-cover-message]{display:block;color:#567763;font-size:12px;line-height:1.55;overflow-wrap:anywhere}
body.nh-blog-composer-page [data-blog-cover-message].is-error{color:#a03939}
body.nh-blog-composer-page .nh-composer-cover__note{font-size:11px;color:#668477;line-height:1.55}

/* nh-blog-gallery-v1 */
body.nh-blog-composer-page .nh-composer-gallery{display:grid;gap:11px;padding:4px 0;color:#25583f}
body.nh-blog-composer-page .nh-composer-gallery__intro{margin:0;color:#667f6d;font-size:12px;line-height:1.55}
body.nh-blog-composer-page .nh-composer-gallery__items{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px}
body.nh-blog-composer-page .nh-composer-gallery__item{margin:0;min-width:0;background:#f0f7ef;border:1px solid #d5e5d7;border-radius:12px;overflow:hidden}
body.nh-blog-composer-page .nh-composer-gallery__item img{display:block;width:100%;height:100px;object-fit:cover}
body.nh-blog-composer-page .nh-composer-gallery__actions{display:flex;justify-content:center;gap:5px;padding:6px}
body.nh-blog-composer-page .nh-composer-gallery__actions button{display:grid;place-items:center;width:34px;height:30px;background:#fff;border:1px solid #d7e4d7;border-radius:7px;cursor:pointer;color:#285d42}
body.nh-blog-composer-page .nh-composer-gallery__actions button:last-child{color:#a34848}
body.nh-blog-composer-page .nh-composer-gallery__actions button:disabled{opacity:.3;cursor:default}
body.nh-blog-composer-page .nh-composer-gallery__actions button:not(:disabled):hover{background:#e2eee2}
body.nh-blog-composer-page .nh-composer-gallery__actions button:focus-visible{outline:2px solid #34804c;outline-offset:2px}
body.nh-blog-composer-page [data-blog-gallery-message]{font-size:12px;color:#597665;line-height:1.5;overflow-wrap:anywhere}
body.nh-blog-composer-page [data-blog-gallery-message].is-error{color:#a03939}
body.nh-blog-composer-page .nh-composer-gallery__drop{padding:16px 10px}
body.nh-blog-composer-page .nh-composer-gallery__drop.is-dragging{border-color:#217e4f;background:#e4f4e9}
@media (max-width: 380px){body.nh-blog-composer-page .nh-composer-gallery__items{grid-template-columns:1fr}body.nh-blog-composer-page .nh-composer-gallery__item img{height:142px}}


/* nh-blog-inline-v1: insertion tools and media staging */
body.nh-blog-composer-page .nh-composer-toolbar button.nh-inline-media-toolbar{width:auto;min-width:72px;height:36px;padding:0 9px;gap:6px;border-color:#cddfce;background:#fff;color:#1b6140;font-size:12px}
body.nh-blog-composer-page .nh-inline-media-panel{margin:12px 0 20px;border:1px solid #d7e6d9;border-radius:14px;padding:16px;background:#f7faf6}
body.nh-blog-composer-page .nh-inline-media-panel__top strong{font-size:14px;color:#20533b;display:flex;gap:8px;align-items:center}
body.nh-blog-composer-page .nh-inline-media-panel__top p{font-size:12px;line-height:1.55;color:#617d6a;margin:5px 0 8px}
body.nh-blog-composer-page .nh-inline-media-items{display:flex;gap:9px;flex-wrap:wrap}
body.nh-blog-composer-page .nh-inline-media-item{display:flex;align-items:center;gap:7px;background:#fff;border:1px solid #d6e5d7;padding:6px;border-radius:9px;max-width:min(100%,290px)}
body.nh-blog-composer-page .nh-inline-media-item img{width:50px;height:44px;object-fit:cover;border-radius:6px}
body.nh-blog-composer-page .nh-inline-media-item span{font-size:11px;max-width:135px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#315b40}
body.nh-blog-composer-page .nh-inline-media-item button{border:0;border-radius:8px;background:#f9edeb;color:#924536;padding:7px;font-size:11px}
body.nh-blog-composer-page .nh-inline-media-message{font-size:12px;color:#587b63;margin:9px 0 0}
body.nh-blog-composer-page .nh-inline-media-message.is-error{color:#a03939}
body.nh-blog-composer-page .nh-inline-preview-image{margin:16px 0;padding:10px;border:1px solid #d5e6da;border-radius:14px;background:#f4faf5}
body.nh-blog-composer-page .nh-inline-preview-image img{max-width:100%;max-height:370px;object-fit:contain;display:block;margin:auto}
body.nh-blog-composer-page .nh-inline-preview-image figcaption{font-size:12px;color:#60806e;margin-top:8px;text-align:center}
body.nh-blog-composer-page .nh-inline-preview-carousel{border:1px solid #d4e4d5;border-radius:14px;padding:12px;margin:16px 0;background:#f5faf5}
body.nh-blog-composer-page .nh-inline-preview-images{display:flex;gap:8px;overflow-x:auto}
body.nh-blog-composer-page .nh-inline-preview-images img{width:190px;height:135px;object-fit:cover;border-radius:9px;flex:0 0 auto}
body.nh-blog-composer-page .nh-inline-preview-carousel small{color:#567766;display:block;margin-top:10px}
body.nh-blog-composer-page .nh-inline-preview-warning{color:#944737;border:1px dashed #d8b8b2;border-radius:9px;padding:13px}
@media(max-width:720px){body.nh-blog-composer-page .nh-composer-toolbar button.nh-inline-media-toolbar{min-width:63px}body.nh-blog-composer-page .nh-inline-media-panel{padding:12px}}

    </style>
    <div class="nh-composer-shell nh-composer-wrap">
        @if($errors->any())
            <div class="nh-composer-alert" role="alert">
                <i class="bi bi-exclamation-circle" aria-hidden="true"></i>
                <div><strong>Проверьте поля публикации</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
            </div>
        @endif
        @if($categories->isEmpty())
            <div class="nh-composer-no-categories">
                <span class="nh-composer-no-categories__icon"><i class="bi bi-folder2-open"></i></span>
                <h2>Пока нет категорий для публикации</h2>
                <p>Администратор должен создать хотя бы одну категорию в разделе «Контент → Категории».</p>
                @if(auth()->user()?->hasRole('admins'))
                    <a class="nh-composer-action nh-composer-action--primary" href="{{ \App\Filament\Resources\TopicsCategoryResource::getUrl('create') }}"><i class="bi bi-plus-lg"></i> Создать категорию</a>
                @endif
            </div>
        @else
            <form method="post" enctype="multipart/form-data" action="{{ $topic ? route('main.blog.update', $topic->id) : route('main.blog.store') }}"
                data-blog-editor-form data-blog-draft-key="nh-composer-v2-{{ auth()->id() }}-{{ $topic?->id ?? 'new' }}">
                @csrf
                @if($topic) @method('PUT') @endif
                <div class="nh-composer-grid">
                    <div class="nh-composer-main">
                        <section class="nh-composer-paper" aria-label="Содержание публикации">
                            <div class="nh-composer-paper__heading">
                                <span class="nh-composer-step">01 · Публикация</span>
                                <span class="nh-composer-paper__sub"><i class="bi bi-file-earmark-richtext" aria-hidden="true"></i> Текст увидят все участники</span>
                            </div>
                            <div class="nh-composer-field">
                                <label for="blog-title">Заголовок <span aria-hidden="true">*</span></label>
                                <input name="name" id="blog-title" type="text" minlength="5" maxlength="180" required
                                    value="{{ old('name', $topic?->name) }}" data-blog-title
                                    placeholder="Например: Как выстраивать график дежурств без накладок?" aria-describedby="blog-title-help">
                                <div class="nh-composer-field__info"><small id="blog-title-help">Одно предложение, которое точно передаёт суть</small><span><b data-blog-title-length>0</b> / 180</span></div>
                                @error('name')<small class="nh-composer-error">{{ $message }}</small>@enderror
                            </div>
                            <div class="nh-composer-field">
                                <label for="blog-description">Краткое описание <span aria-hidden="true">*</span></label>
                                <textarea name="description" id="blog-description" rows="3" minlength="10" maxlength="700" required
                                    data-blog-description placeholder="О чём эта публикация и кому она будет полезна?">{{ old('description', $topic?->getRawOriginal('description')) }}</textarea>
                                <div class="nh-composer-field__info"><small>Появится в карточке темы и в результатах поиска</small><span><b data-blog-description-length>0</b> / 700</span></div>
                                @error('description')<small class="nh-composer-error">{{ $message }}</small>@enderror
                            </div>
                            <div class="nh-composer-field nh-composer-field--body">
                                <div class="nh-composer-label-row"><label for="blog-content">Текст публикации <span aria-hidden="true">*</span></label><span class="nh-composer-mini-help">Markdown · <b data-blog-length>0</b> / 25 000</span></div>
                                <div class="nh-composer-editor-frame" data-blog-editor-frame>
                                    <div class="nh-composer-toolbar" role="toolbar" aria-label="Форматирование текста">
                                        <div class="nh-composer-toolbar__group" aria-label="Начертание">
                                            <button type="button" data-action="bold" title="Жирный (Ctrl+B)" aria-label="Жирный"><b>B</b></button>
                                            <button type="button" data-action="italic" title="Курсив (Ctrl+I)" aria-label="Курсив"><em>I</em></button>
                                            <button type="button" data-action="strike" title="Зачёркнутый" aria-label="Зачёркнутый"><s>S</s></button>
                                            <button type="button" data-action="underline" title="Подчёркнутый" aria-label="Подчёркнутый"><u>U</u></button>
                                        </div>
                                        <div class="nh-composer-toolbar__group" aria-label="Структура">
                                            <button type="button" data-action="h2" title="Заголовок H2" aria-label="Заголовок H2"><span>H2</span></button>
                                            <button type="button" data-action="h3" title="Заголовок H3" aria-label="Заголовок H3"><span>H3</span></button>
                                            <button type="button" data-action="quote" title="Цитата" aria-label="Цитата"><i class="bi bi-quote" aria-hidden="true"></i></button>
                                        </div>
                                        <div class="nh-composer-toolbar__group" aria-label="Списки">
                                            <button type="button" data-action="bullet" title="Маркированный список" aria-label="Маркированный список"><i class="bi bi-list-ul" aria-hidden="true"></i></button>
                                            <button type="button" data-action="numbered" title="Нумерованный список" aria-label="Нумерованный список"><i class="bi bi-list-ol" aria-hidden="true"></i></button>
                                            <button type="button" data-action="checklist" title="Чеклист" aria-label="Чеклист"><i class="bi bi-list-check" aria-hidden="true"></i></button>
                                        </div>
                                        <div class="nh-composer-toolbar__group" aria-label="Вставка">
                                            <button type="button" class="nh-inline-media-toolbar" data-blog-inline-insert="image" title="Вставить фотографию в текст в позиции курсора" aria-label="Вставить фотографию в текст"><i class="bi bi-image" aria-hidden="true"></i><span>Фото</span></button>
                                            <button type="button" class="nh-inline-media-toolbar" data-blog-inline-insert="carousel" title="Вставить карусель в текст в позиции курсора" aria-label="Вставить карусель в текст"><i class="bi bi-images" aria-hidden="true"></i><span>Карусель</span></button>
                                            <button type="button" data-action="link" title="Добавить ссылку" aria-label="Добавить ссылку"><i class="bi bi-link-45deg" aria-hidden="true"></i></button>
                                            <button type="button" data-action="code" title="Код в строке" aria-label="Код в строке"><span>&lt;/&gt;</span></button>
                                            <button type="button" data-action="codeblock" title="Блок кода" aria-label="Блок кода"><i class="bi bi-braces" aria-hidden="true"></i></button>
                                            <button type="button" data-action="separator" title="Разделитель" aria-label="Разделитель"><span>―</span></button>
                                        </div>
                                        <div class="nh-composer-toolbar__group" aria-label="История">
                                            <button type="button" data-action="undo" title="Отменить (Ctrl+Z)" aria-label="Отменить"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i></button>
                                            <button type="button" data-action="redo" title="Повторить (Ctrl+Y)" aria-label="Повторить"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i></button>
                                        </div>
                                        <div class="nh-composer-toolbar__group nh-composer-toolbar__group--last">
                                            <button type="button" data-action="fullscreen" title="На весь экран (Esc — выход)" aria-label="На весь экран" aria-pressed="false"><i class="bi bi-arrows-fullscreen" aria-hidden="true"></i></button>
                                        </div>
                                    </div>
                                    <div class="nh-composer-editor-tabs" role="tablist" aria-label="Режим редактора">
                                        <button type="button" data-view="edit" class="is-active" role="tab" aria-selected="true" aria-controls="nh-composer-input"><i class="bi bi-pencil-square"></i> Редактор</button>
                                        <button type="button" data-view="preview" role="tab" aria-selected="false" aria-controls="nh-composer-preview"><i class="bi bi-eye"></i> Предпросмотр</button>
                                        <span class="nh-composer-editor-tabs__hint"><i class="bi bi-shield-check"></i> Безопасная разметка</span>
                                    </div>
                                    <textarea name="content" id="blog-content" rows="17" minlength="20" maxlength="25000" required data-blog-content
                                        placeholder="Начните писать. Разбейте текст на абзацы, добавьте подзаголовки, списки и ссылки…">{{ old('content', $topic?->getRawOriginal('content')) }}</textarea>
                                    <div id="nh-composer-preview" class="nh-composer-preview" data-blog-rendered-preview role="tabpanel" aria-label="Предпросмотр текста" hidden>
                                        <p class="nh-composer-preview__empty">Здесь появится предварительное оформление публикации.</p>
                                    </div>
                                    <div class="nh-composer-editor-foot"><span><i class="bi bi-info-circle"></i> Предпросмотр приблизительный; итог зависит от Markdown-рендерера сайта.</span><span><b data-blog-word-count>0</b> слов · <b data-blog-read-time>0</b> мин чтения</span></div>
                                </div>
                                <section class="nh-inline-media-panel" aria-label="Изображения в тексте статьи">
                                    <div class="nh-inline-media-panel__top"><div><strong><i class="bi bi-images" aria-hidden="true"></i> Изображения внутри статьи</strong><p>Поставьте курсор между абзацами и нажмите «Фото» или «Карусель» в панели редактора. Блок можно перенести вместе с маркером.</p></div></div>
                                    <input type="file" accept="image/jpeg,image/png,image/webp" data-blog-inline-picker hidden>
                                    <div data-blog-inline-file-inputs></div>
                                    <div class="nh-inline-media-items" data-blog-inline-tray></div>
                                    <p class="nh-inline-media-message" data-blog-inline-message role="status" aria-live="polite"></p>
                                    @php
                                        $blogInlineExisting = ($topic?->getMedia('blog_inline') ?? collect())
                                            ->map(fn ($item) => ['id' => $item->id, 'url' => $item->getUrl(), 'name' => $item->name])
                                            ->values()->all();
                                    @endphp
                                    <script type="application/json" data-blog-inline-existing>@json($blogInlineExisting)</script>
                                    @error('inline_media')<small class="nh-composer-error">{{ $message }}</small>@enderror
                                    @error('inline_media.*')<small class="nh-composer-error">{{ $message }}</small>@enderror
                                </section>
                                <small class="nh-composer-safety">Не публикуйте персональные медицинские данные пациентов, номера карт и результаты обследований, позволяющие установить личность. Изображения: до 5 МБ каждое, до 16 Мп (6000 px по стороне), суммарно до 50 МБ новых файлов за одну отправку.</small>
                                @error('content')<small class="nh-composer-error">{{ $message }}</small>@enderror
                            </div>
                        </section>
                        <div class="nh-composer-bottom-actions">
                            <div data-blog-save-state class="nh-composer-save-state" role="status" aria-live="polite"><i class="bi bi-cloud-check"></i> Черновик хранится на этом устройстве</div>
                            <div class="nh-composer-bottom-actions__buttons">
                                <a class="nh-composer-action nh-composer-action--quiet" data-blog-cancel href="{{ $topic ? route('main.blog.topic', $topic->id) : route('main.blog') }}">Выйти</a>
                                <button type="button" class="nh-composer-action nh-composer-action--secondary" data-blog-save-draft><i class="bi bi-save2"></i> Сохранить локально</button>
                                <button type="submit" class="nh-composer-action nh-composer-action--primary"><i class="bi bi-send-check"></i> {{ $topic ? 'Сохранить изменения' : 'Опубликовать тему' }}</button>
                            </div>
                        </div>
                    </div>
                    <aside class="nh-composer-sidebar" aria-label="Настройки публикации">
                        <section class="nh-composer-side-card">
                            <div class="nh-composer-side-card__heading"><span class="nh-composer-step">02 · Настройки</span><i class="bi bi-sliders2"></i></div>
                            <h2>Параметры публикации</h2>
                            <div class="nh-composer-field nh-composer-field--category">
                                <label for="blog-category">Категория <span aria-hidden="true">*</span></label>
                                <select name="topics_category_id" id="blog-category" required data-blog-category>
                                    <option value="">Выберите категорию</option>
                                    @foreach($categories as $category)
                                        <option value="{{ $category->id }}" @selected((int)old('topics_category_id', $topic?->topics_category_id) === (int)$category->id)>{{ $category->name }}</option>
                                    @endforeach
                                </select>
                                <small>Помогает найти тему в общем каталоге.</small>
                                @error('topics_category_id')<small class="nh-composer-error">{{ $message }}</small>@enderror
                            </div>
                            <div class="nh-composer-side-card__divider"></div>
                            <div class="nh-composer-cover" data-blog-cover-field>
                                @php($currentCoverUrl = $topic?->getFirstMediaUrl('blog_cover') ?: '')
                                <label class="nh-composer-cover__title" for="nh-blog-cover">Обложка публикации <span>необязательно</span></label>
                                <div class="nh-composer-cover__preview" data-blog-cover-preview @if(!$currentCoverUrl) hidden @endif>
                                    <img data-blog-cover-image src="{{ $currentCoverUrl }}" alt="Предварительный вид обложки">
                                    <button type="button" class="nh-composer-cover__remove" data-blog-cover-clear>
                                        <i class="bi bi-trash3" aria-hidden="true"></i> Убрать изображение
                                    </button>
                                </div>
                                <label class="nh-composer-cover__drop" data-blog-cover-drop for="nh-blog-cover">
                                    <input type="file" id="nh-blog-cover" name="cover" accept="image/jpeg,image/png,image/webp" data-blog-cover-input aria-describedby="nh-blog-cover-help">
                                    <span class="nh-composer-cover__icon"><i class="bi bi-image" aria-hidden="true"></i></span>
                                    <strong>{{ $currentCoverUrl ? 'Заменить обложку' : 'Добавить изображение' }}</strong>
                                    <span>Нажмите или перетащите файл</span>
                                </label>
                                <input type="hidden" name="remove_cover" value="0" data-blog-cover-remove>
                                <small id="nh-blog-cover-help" data-blog-cover-message>JPG, PNG или WebP · до 5 МБ. Изображение появится в ленте и статье.</small>
                                @error('cover')<small class="nh-composer-error" role="alert">{{ $message }}</small>@enderror
                                <small class="nh-composer-cover__note">Локальный черновик сохраняет текст, но файл нужно выбрать заново.</small>
                            </div>
                            <div class="nh-composer-side-card__divider"></div>
                            <div class="nh-composer-gallery" data-blog-gallery-field>
                                @php($currentGallery = $topic?->getMedia('blog_gallery') ?? collect())
                                <label class="nh-composer-cover__title" for="nh-blog-gallery">Карусель фотографий <span>необязательно · до 10 изображений</span></label>
                                <p class="nh-composer-gallery__intro">Показывается внутри статьи отдельно от обложки. Порядок слайдов можно изменить стрелками.</p>
                                <div class="nh-composer-gallery__items" data-blog-gallery-items>
                                    @foreach($currentGallery as $galleryItem)
                                        <figure class="nh-composer-gallery__item" data-blog-gallery-item data-existing-id="{{ $galleryItem->id }}">
                                            <img src="{{ $galleryItem->getUrl() }}" alt="Слайд {{ $loop->iteration }}" loading="lazy">
                                            <figcaption class="nh-composer-gallery__actions">
                                                <button type="button" data-gallery-up aria-label="Переместить выше" title="Переместить выше"><i class="bi bi-arrow-left" aria-hidden="true"></i></button>
                                                <button type="button" data-gallery-down aria-label="Переместить ниже" title="Переместить ниже"><i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                                                <button type="button" data-gallery-remove aria-label="Удалить слайд" title="Удалить слайд"><i class="bi bi-trash3" aria-hidden="true"></i></button>
                                            </figcaption>
                                        </figure>
                                    @endforeach
                                </div>
                                <label class="nh-composer-cover__drop nh-composer-gallery__drop" for="nh-blog-gallery" data-blog-gallery-drop>
                                    <input type="file" id="nh-blog-gallery" name="gallery[]" multiple accept="image/jpeg,image/png,image/webp" data-blog-gallery-input aria-describedby="nh-blog-gallery-help">
                                    <span class="nh-composer-cover__icon"><i class="bi bi-images" aria-hidden="true"></i></span>
                                    <strong>Добавить слайды</strong>
                                    <span>Выберите несколько фотографий или перетащите их сюда</span>
                                </label>
                                <div data-blog-gallery-remove-inputs></div>
                                <input type="hidden" name="gallery_sort" value="" data-blog-gallery-sort>
                                <small id="nh-blog-gallery-help" data-blog-gallery-message>JPG, PNG и WebP, до 5 МБ каждый. Изображения отправятся при публикации.</small>
                                @error('gallery')<small class="nh-composer-error" role="alert">{{ $message }}</small>@enderror
                                @error('gallery.*')<small class="nh-composer-error" role="alert">{{ $message }}</small>@enderror
                                @error('remove_gallery')<small class="nh-composer-error" role="alert">{{ $message }}</small>@enderror
                                @error('gallery_sort')<small class="nh-composer-error" role="alert">{{ $message }}</small>@enderror
                                <small class="nh-composer-cover__note">Локальный черновик сохраняет только текст. Новые фото после обновления страницы нужно выбрать заново.</small>
                            </div>
                            <div class="nh-composer-side-card__divider"></div>
                            <span class="nh-composer-eyebrow">Готовая структура</span>
                            <p class="nh-composer-side-card__hint">Начните с шаблона, если не знаете, как построить текст.</p>
                            <div class="nh-composer-template-list">
                                <button type="button" data-blog-template="question"><i class="bi bi-question-circle"></i><span>Вопрос коллегам</span><i class="bi bi-plus-lg"></i></button>
                                <button type="button" data-blog-template="experience"><i class="bi bi-journal-check"></i><span>Разбор опыта</span><i class="bi bi-plus-lg"></i></button>
                                <button type="button" data-blog-template="review"><i class="bi bi-journal-text"></i><span>Обзор или новость</span><i class="bi bi-plus-lg"></i></button>
                            </div>
                        </section>
                        <details class="nh-composer-side-card nh-composer-side-card--preview" aria-label="Предварительный вид темы">
                            <summary><i class="bi bi-eye" aria-hidden="true"></i> Как увидят тему <i class="bi bi-chevron-down" aria-hidden="true"></i></summary>
                            <div>
                                <span class="nh-composer-mini-card__category" data-blog-preview-category>Категория не выбрана</span>
                                <h3 data-blog-preview-title>Название вашей темы</h3>
                                <p data-blog-preview-description>Здесь появится краткое описание, которое увидят участники сообщества.</p>
                                <div class="nh-composer-mini-card__meta"><i class="bi bi-person-circle"></i> {{ auth()->user()?->login ?? 'Вы' }} <span>·</span> {{ now()->format('d.m.Y') }}</div>
                            </div>
                        </details>
                        <div class="nh-composer-mini-note"><i class="bi bi-shield-check" aria-hidden="true"></i><span>Не указывайте персональные медицинские данные. Черновик сохраняется только в этом браузере.</span></div>
                    </aside>
                </div>
                <div class="nh-composer-draft-banner" data-blog-draft-banner hidden role="status" aria-live="polite">
                    <div><strong>Найден локальный черновик</strong><p data-blog-draft-time>Сохранён ранее в этом браузере</p></div>
                    <div><button type="button" data-blog-restore-draft>Восстановить</button><button type="button" data-blog-discard-draft>Удалить</button></div>
                </div>
            </form>
        @endif
    </div>
@endsection
