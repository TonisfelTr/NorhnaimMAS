@extends('layouts.welcome')
@section('title', 'Блог и обсуждения')
@section('body_class', 'nh-public-page nh-blog-page nh-blog-v3 nh-blog-v4')
@section('assets')
    @include('main.partials.blog-cover-styles')
    @include('main.partials.blog-list-rating-styles')
    <link rel="stylesheet" href="{{ asset('assets/css/norhnaim-blog.css') }}">
    <style data-nh-blog-v4-inline="true">
/* Norhnaim / Community index v4. Visual changes only; other blog pages keep v3 styles. */
body.nh-blog-v4 {
  --nh-forest: #17483d;
  --nh-forest-deep: #103b31;
  --nh-ink: #1a3e34;
  --nh-muted: #637a6e;
  --nh-lime: #d7ecbd;
  --nh-cream: #f7f6f0;
  background: #f7f7f2;
  color: var(--nh-ink);
  font-family: Manrope, Inter, 'Segoe UI', sans-serif;
}
.nh-blog-v4 h1, .nh-blog-v4 h2, .nh-blog-v4 h3, .nh-blog-v4 input, .nh-blog-v4 select, .nh-blog-v4 button {
  font-family: Manrope, Inter, 'Segoe UI', sans-serif;
}
.nh-blog-v4 a:focus-visible, .nh-blog-v4 button:focus-visible, .nh-blog-v4 summary:focus-visible,
.nh-blog-v4 input:focus-visible, .nh-blog-v4 select:focus-visible {
  outline: 3px solid #8fcba5;
  outline-offset: 3px;
}
.nh-blog-v4 .nh-blog-hero {
  position: relative;
  isolation: isolate;
  overflow: hidden;
  padding: 25px 0 124px;
  background: radial-gradient(circle at 84% 7%, rgba(114,178,142,.19) 0%, transparent 36%),
              radial-gradient(circle at 4% 98%, rgba(52,115,93,.19), transparent 44%),
              linear-gradient(118deg, #123b31 2%, #174c3e 56%, #20594a 100%);
  border: none;
}
.nh-blog-v4 .nh-blog-hero::before, .nh-blog-v4 .nh-blog-hero::after {
  content: '';
  pointer-events: none;
  position: absolute;
  z-index: -1;
  border-radius: 50%;
  border: 1px solid rgba(222,239,220,.11);
}
.nh-blog-v4 .nh-blog-hero::before { width: 690px; height: 690px; top: -420px; right: -210px; }
.nh-blog-v4 .nh-blog-hero::after  { width: 470px; height: 470px; top: -255px; right: -95px; }
body.nh-blog-v4 .nh-blog-hero__inner, body.nh-blog-v4 .nh-blog-shell {
  width: min(1216px, calc(100% - 56px));
  max-width: none;
  margin-inline: auto;
}
.nh-blog-v4 .nh-blog-hero__inner { display: block; position: relative; z-index: 1; }
.nh-blog-v4 .nh-blog-breadcrumb {
  display:flex; align-items:center; gap:11px; margin-bottom:33px;
  color:#bed6c8; font-size:12px; font-weight:600;
}
.nh-blog-v4 .nh-blog-breadcrumb a { color: #c6dbce; }
.nh-blog-v4 .nh-blog-breadcrumb a:hover { color: #fff; }
.nh-blog-v4 .nh-blog-breadcrumb i { font-size:9px; opacity:.65; }
.nh-blog-v4 .nh-blog-hero__grid { display:grid; grid-template-columns: minmax(0,1.08fr) minmax(310px,.72fr); gap:clamp(35px, 5vw, 95px); align-items:center; }
.nh-blog-v4 .nh-blog-hero__copy { max-width: 720px; }
.nh-blog-v4 .nh-blog-hero__eyebrow {
  display:inline-flex; gap:10px; align-items:center; padding:0;
  color:#bcd8ca; letter-spacing:.13em; text-transform:uppercase; font-weight:800; font-size:11px;
}
.nh-blog-v4 .nh-blog-hero__eyebrow-dot { width:8px; height:8px; border-radius:50%; background:#caebae; box-shadow:0 0 0 5px rgba(202,235,174,.14); }
.nh-blog-v4 .nh-blog-hero h1 {
  margin:20px 0 18px; font-size:clamp(2.6rem, 4.7vw, 4.6rem); font-weight:800; letter-spacing:-.055em;
  line-height:1.13; color:#fff; max-width:710px;
}
.nh-blog-v4 .nh-blog-hero h1 span { color: #d3edbe; }
.nh-blog-v4 .nh-blog-hero p {
  margin:0; max-width:615px; color:#d5e7db;
  line-height:1.8; font-size:clamp(14px,1.4vw,16px); font-weight:500;
}
.nh-blog-v4 .nh-blog-hero__cta { display:flex; flex-wrap:wrap; gap:15px 26px; align-items:center; margin-top:31px; }
.nh-blog-v4 .nh-blog-button { border-radius:13px; font-weight:750; font-size:13px; min-height:46px; gap:9px; }
.nh-blog-v4 .nh-blog-button--primary { color:#fff; background:#1b5645; border-color:#1b5645; }
.nh-blog-v4 .nh-blog-button--primary:hover { color:#fff; background:#123e32; border-color:#123e32; }
.nh-blog-v4 .nh-blog-button--light { color:#235344; background:#fff; border:1px solid #dfe9df; }
.nh-blog-v4 .nh-blog-hero__cta .nh-blog-button--primary {
  display:inline-flex; gap:12px; padding:16px 21px; min-height:54px;
  color:#143f30; background:#d8ecc2; border-color:#d8ecc2;
  box-shadow: 0 9px 28px rgba(6,23,17,.14);
}
.nh-blog-v4 .nh-blog-hero__cta .nh-blog-button--primary:hover { background:#e9f5d6; color:#173d30; transform:translateY(-2px); }
.nh-blog-v4 .nh-blog-hero__explore { display:inline-flex; align-items:center; gap:11px; color:#d7e8d8; font-size:13px; font-weight:750; }
.nh-blog-v4 .nh-blog-hero__explore:hover { color:#fff; }
.nh-blog-v4 .nh-blog-hero__explore i { font-size:14px; }
.nh-blog-v4 .nh-blog-hero__verify { color:#e4e9d8; display:inline-flex; align-items:center; gap:9px; font-size:13px; }
.nh-blog-v4 .nh-blog-hero__admin { display:inline-flex; gap:7px; color:#bad1c3; margin-top:20px; font-size:12px; }
.nh-blog-v4 .nh-blog-hero__admin:hover { color:#fff; }
.nh-blog-v4 .nh-blog-hero__visual { width:100%; min-width:0; }
.nh-blog-v4 .nh-blog-quote {
  position:relative; isolation:isolate; min-height:288px; padding:27px 29px;
  background:#fafaf3; color:#1e4638; border:1px solid rgba(255,255,255,.9);
  border-radius:23px; box-shadow:0 18px 70px rgba(8,33,25,.22);
  transform:rotate(1.7deg);
}
.nh-blog-v4 .nh-blog-quote::before {
  content:''; position:absolute; z-index:-1; inset:12px -12px -12px 12px;
  background:#c5d9c3; border-radius:22px; transform:rotate(3deg); opacity:.40;
}
.nh-blog-v4 .nh-blog-quote__top { display:flex; justify-content:space-between; align-items:center; gap:12px; }
.nh-blog-v4 .nh-blog-quote__top > i { color:#9ab8a0; font-size:24px; }
.nh-blog-v4 .nh-blog-quote__tag { display:inline-flex; align-items:center; gap:8px; font-weight:800; font-size:10px; letter-spacing:.09em; text-transform:uppercase; color:#567b66; }
.nh-blog-v4 .nh-blog-quote > p {
  font-size:clamp(22px,2.1vw,30px); letter-spacing:-.035em; font-weight:800; line-height:1.3;
  color:#204d3d; margin:24px 0 29px;
}
.nh-blog-v4 .nh-blog-quote > p em { font-style:normal; color:#5b9475; }
.nh-blog-v4 .nh-blog-quote__bottom { display:flex; align-items:center; gap:15px; padding-top:16px; border-top:1px solid #dce5d9; }
.nh-blog-v4 .nh-blog-quote__marks { display:flex; padding-left:8px; flex-shrink:0; }
.nh-blog-v4 .nh-blog-quote__marks span { margin-left:-8px; width:32px; height:32px; display:grid; place-items:center; border-radius:50%; background:#e8f1e4; border:2px solid #fafaf3; color:#3e6e55; font-size:13px; }
.nh-blog-v4 .nh-blog-quote__marks span:nth-child(2) { background:#d2e8cd; }
.nh-blog-v4 .nh-blog-quote__marks span:nth-child(3) { background:#f1e8d2; color:#8f7950; }
.nh-blog-v4 .nh-blog-quote__bottom strong, .nh-blog-v4 .nh-blog-quote__bottom small { display:block; }
.nh-blog-v4 .nh-blog-quote__bottom strong {font-size:10px; font-weight:850; letter-spacing:-.01em; color:#315241; }
.nh-blog-v4 .nh-blog-quote__bottom small { color:#81958a; margin-top:3px; font-size:10px; }

/* The filter card overlaps the hero. All controls keep their original GET names. */
.nh-blog-v4 .nh-blog-shell { position:relative; z-index:3; padding-bottom:74px; }
.nh-blog-v4 .nh-blog-notice { margin-bottom:13px; }
.nh-blog-v4 .nh-blog-search-form {
  display:grid; grid-template-columns:minmax(0,1fr) 235px 134px; align-items:end;
  gap:12px; margin:-70px 0 36px; padding:24px 26px 15px;
  background:#fff; border:1px solid #e1e9df; border-radius:24px;
  box-shadow:0 17px 58px rgba(17,54,39,.14);
}
.nh-blog-v4 .nh-blog-search-form__intro { display:flex; align-items:center; gap:13px; grid-column:1/-1; margin-bottom:6px; }
.nh-blog-v4 .nh-blog-search-form__intro-icon { display:grid; place-items:center; flex:0 0 auto; width:44px; height:44px; border-radius:13px; background:#eff5ed; color:#2f704f; font-size:18px; }
.nh-blog-v4 .nh-blog-search-form__intro strong, .nh-blog-v4 .nh-blog-search-form__intro span { display:block; }
.nh-blog-v4 .nh-blog-search-form__intro strong { font-weight:850; color:#23493c; font-size:16px; }
.nh-blog-v4 .nh-blog-search-form__intro span { font-size:12px; color:#879b8d; margin-top:2px; }
.nh-blog-v4 .nh-blog-search-form__input { position:relative; min-width:0; }
.nh-blog-v4 .nh-blog-search-form__input i { left:19px; font-size:16px; color:#779487; }
.nh-blog-v4 .nh-blog-search-form input,.nh-blog-v4 .nh-blog-search-form select {
  min-height:53px; width:100%; color:#2e5144; font-size:13px;
  border:1px solid #dce6da; background:#fafcf9; border-radius:13px;
}
.nh-blog-v4 .nh-blog-search-form__input input { padding-left:50px; }
.nh-blog-v4 .nh-blog-search-form input::placeholder { color:#93a69b; }
.nh-blog-v4 .nh-blog-search-form > .nh-blog-button { min-height:53px; border-radius:13px; font-size:13px; }
.nh-blog-v4 .nh-blog-filters { grid-column:1/-1; background:transparent; border:0; border-top:1px solid #edf1ed; border-radius:0; margin-top:5px; }
.nh-blog-v4 .nh-blog-filters > summary {
  display:flex; align-items:center; justify-content:space-between; gap:15px;
  padding:15px 1px 5px; color:#436554; font-weight:800; font-size:12px;
}
.nh-blog-v4 .nh-blog-filters > summary > span { display:inline-flex; flex-wrap:wrap; align-items:center; gap:8px; }
.nh-blog-v4 .nh-blog-filters > summary small { font-weight:500; color:#93a69a; margin-left:8px; }
.nh-blog-v4 .nh-blog-filters > summary > i { transition:transform .2s ease; }
.nh-blog-v4 .nh-blog-filters[open] > summary > i { transform:rotate(180deg); }
.nh-blog-v4 .nh-blog-filters__panel { padding:15px 0 7px; border-top:0; }
.nh-blog-v4 .nh-blog-filters__panel label { color:#436254; }
.nh-blog-v4 .nh-blog-filters__panel input,.nh-blog-v4 .nh-blog-filters__panel select { min-height:45px; background:#fff; }

/* Categories / latest stream */
.nh-blog-v4 .nh-blog-categories-header { margin-top:34px; margin-bottom:13px; }
.nh-blog-v4 .nh-blog-categories-header > div { display:grid; gap:5px; }
.nh-blog-v4 .nh-blog-categories-header .nh-blog-eyebrow { font-size:10px; letter-spacing:.15em; color:#759583; }
.nh-blog-v4 .nh-blog-categories-header strong { font-size:18px; font-weight:850; letter-spacing:-.025em; color:#25483b; }
.nh-blog-v4 .nh-blog-categories { padding:0 0 28px; margin-bottom:11px; gap:9px; border-bottom:1px solid #e4eae3; }
.nh-blog-v4 .nh-blog-category {
  display:inline-flex; align-items:center; justify-content:center; gap:9px; padding:12px 16px;
  border-radius:13px; border:1px solid #dee8de; background:#fff;
  font-size:12px; font-weight:750; color:#4e705d;
  box-shadow:0 2px 6px rgba(39,77,49,.015);
}
.nh-blog-v4 .nh-blog-category:hover { background:#eff6ed; border-color:#b8d8bb; color:#1a5b3e; }
.nh-blog-v4 .nh-blog-category.is-active { background:#1e5542; border-color:#1e5542; color:#fff; box-shadow:0 6px 16px rgba(31,83,60,.12); }
.nh-blog-v4 .nh-blog-content-grid { display:grid; grid-template-columns:minmax(0,1fr) 300px; align-items:start; gap:27px; padding-top:12px; }
.nh-blog-v4 .nh-blog-stream { min-width:0; scroll-margin-top:24px; }
.nh-blog-v4 .nh-blog-section-head { gap:16px; margin:12px 0 22px; }
.nh-blog-v4 .nh-blog-section-head .nh-blog-eyebrow { font-size:10px; color:#759583; }
.nh-blog-v4 .nh-blog-section-head h2 { font-size:clamp(24px,2.6vw,32px); font-weight:850; margin:8px 0 0; color:#214439; }
.nh-blog-v4 .nh-blog-count { background:#e9f1e7; color:#4d765d; border:1px solid #dce9db; }
.nh-blog-v4 .nh-blog-count i { margin-right:4px; }
.nh-blog-v4 .nh-blog-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:18px; }
.nh-blog-v4 .nh-blog-topic { border-radius:22px; border:1px solid #e0e9df; padding:26px; min-height:260px; }
.nh-blog-v4 .nh-blog-topic--featured {
  grid-column:span 2; min-height:260px;
  background:radial-gradient(circle at 91% 25%, #f0f7e9, transparent 37%),#fff;
  border:1px solid #cfe2d1; position:relative; overflow:hidden;
}
.nh-blog-v4 .nh-blog-topic--featured::after { content:'“'; position:absolute; right:34px; top:-54px; font-size:250px; line-height:1; font-weight:850; font-family:Georgia,serif; color:rgba(64,124,80,.075); pointer-events:none; }
.nh-blog-v4 .nh-blog-topic__category { background:#ecf5e9; color:#27634b; border-radius:9px; font-size:11px; }
.nh-blog-v4 .nh-blog-topic__date { color:#85998e; font-size:11px; }
.nh-blog-v4 .nh-blog-topic h3 { font-size:clamp(18px,1.8vw,22px); line-height:1.36; letter-spacing:-.035em; }
.nh-blog-v4 .nh-blog-topic--featured h3 { font-size:clamp(23px,2.3vw,30px); max-width:560px; }
.nh-blog-v4 .nh-blog-topic p { font-size:13px; line-height:1.85; }
.nh-blog-v4 .nh-blog-topic--featured p { max-width:600px; font-size:14px; }
.nh-blog-v4 .nh-blog-topic__bottom { border-top:1px solid #e8eee7; }
.nh-blog-v4 .nh-blog-topic__read { color:#236144; }
.nh-blog-v4 .nh-blog-topic__read i { margin-left:4px; }

/* Empty state fills the main column instead of a small centered placeholder */
.nh-blog-v4 .nh-blog-empty {
  text-align:left; display:grid; grid-template-columns:minmax(160px,.72fr) minmax(0,1.4fr);
  align-items:center; gap:27px; min-height:355px; padding:38px 36px;
  margin:0 0 40px; border-radius:25px; background:#fff;
  border:1px solid #e1e8df; box-shadow:0 10px 32px rgba(33,73,53,.035);
}
.nh-blog-v4 .nh-blog-empty__visual { width:100%; height:230px; position:relative; display:grid; place-items:center; }
.nh-blog-v4 .nh-blog-empty__orb { width:188px; height:188px; border-radius:50%; background:radial-gradient(circle at 28% 25%,#e2edda,#d4e4cb); }
.nh-blog-v4 .nh-blog-empty__message {
  display:flex; flex-direction:column; gap:9px; position:absolute; width:164px; height:112px; padding:19px;
  border-radius:18px; box-shadow:0 14px 29px rgba(41,81,56,.12);
}
.nh-blog-v4 .nh-blog-empty__message--front { left:calc(50% - 110px); top:62px; background:#fff; transform:rotate(-8deg); }
.nh-blog-v4 .nh-blog-empty__message--front i { font-size:20px; color:#2e7456; }
.nh-blog-v4 .nh-blog-empty__message--front span { height:6px; border-radius:5px; background:#e5eee4; }
.nh-blog-v4 .nh-blog-empty__message--front span:last-child { width:60%; }
.nh-blog-v4 .nh-blog-empty__message--back { justify-content:center; align-items:center; left:calc(50% + 17px); top:34px; width:70px; height:70px; background:#1d5845; color:#dce9b8; transform:rotate(15deg); }
.nh-blog-v4 .nh-blog-empty__message--back i { font-size:24px; }
.nh-blog-v4 .nh-blog-empty__copy { position:relative; }
.nh-blog-v4 .nh-blog-empty h3 { color:#21493a; font-weight:850; font-size:clamp(24px,2.35vw,31px); letter-spacing:-.045em; line-height:1.27; margin:11px 0 10px; }
.nh-blog-v4 .nh-blog-empty p { font-size:14px; color:#70897a; line-height:1.8; margin:0 0 24px; }
.nh-blog-v4 .nh-blog-empty__actions { justify-content:flex-start; }
.nh-blog-v4 .nh-blog-empty .nh-blog-button { padding:14px 20px; min-height:50px; }

/* Contextual, helpful sidebar */
.nh-blog-v4 .nh-blog-aside { padding-top:72px; display:grid; gap:16px; }
.nh-blog-v4 .nh-blog-side-card { border-radius:23px; padding:27px 25px; border:1px solid #e2e9df; background:#fff; }
.nh-blog-v4 .nh-blog-side-card--intro { background:linear-gradient(145deg,#eaf2e5,#f4f6ed); border-color:#dce9d5; }
.nh-blog-v4 .nh-blog-side-card__overline { display:flex; align-items:center; gap:8px; color:#6b9376; font-size:10px; font-weight:850; letter-spacing:.105em; }
.nh-blog-v4 .nh-blog-side-card h3 { font-weight:850; letter-spacing:-.04em; font-size:clamp(22px,2vw,26px); line-height:1.28; margin:18px 0 13px; color:#204736; }
.nh-blog-v4 .nh-blog-side-card h3 em { font-style:normal; color:#5d8d64; }
.nh-blog-v4 .nh-blog-side-card > p { font-size:12px; line-height:1.8; color:#63806b; margin:0; }
.nh-blog-v4 .nh-blog-side-steps { border-top:1px solid #d8e6d5; margin-top:23px; padding-top:10px; display:grid; }
.nh-blog-v4 .nh-blog-side-steps > div { display:flex; align-items:center; gap:13px; border-bottom:1px solid #dce7d7; padding:12px 0; }
.nh-blog-v4 .nh-blog-side-steps > div:last-child { border-bottom:0; }
.nh-blog-v4 .nh-blog-side-steps span { color:#80a083; font-size:11px; font-weight:800; }
.nh-blog-v4 .nh-blog-side-steps strong { color:#345846; font-size:12px; font-weight:750; }
.nh-blog-v4 .nh-blog-side-card--safe { display:flex; align-items:flex-start; gap:14px; padding:22px 20px; background:#fff; }
.nh-blog-v4 .nh-blog-side-card--safe > i { background:#edf5eb; color:#3b8561; padding:12px; border-radius:13px; font-size:18px; }
.nh-blog-v4 .nh-blog-side-card--safe strong { display:block; color:#315444; font-size:13px; }
.nh-blog-v4 .nh-blog-side-card--safe p { color:#84998b; margin:6px 0 0; font-size:11px; line-height:1.7; }

@@media (max-width:1060px) {
  .nh-blog-v4 .nh-blog-hero__grid { gap:35px; grid-template-columns:minmax(0,1fr) minmax(275px,.72fr); }
  .nh-blog-v4 .nh-blog-content-grid { grid-template-columns:minmax(0,1fr) 262px; gap:17px; }
  .nh-blog-v4 .nh-blog-search-form { grid-template-columns:minmax(0,1fr) 200px 116px; }
  .nh-blog-v4 .nh-blog-empty { grid-template-columns:165px minmax(0,1fr); gap:15px; padding:30px 26px; }
}
@@media (max-width:830px) {
  .nh-blog-v4 .nh-blog-hero { padding-bottom:112px; }
  .nh-blog-v4 .nh-blog-hero__grid { grid-template-columns:1fr; gap:26px; }
  .nh-blog-v4 .nh-blog-hero__visual { display:none; }
  .nh-blog-v4 .nh-blog-hero h1 { font-size:clamp(2.4rem,7vw,3.8rem); }
  .nh-blog-v4 .nh-blog-content-grid { grid-template-columns:1fr; }
  .nh-blog-v4 .nh-blog-aside { padding-top:0; grid-template-columns:1fr 1fr; }
  .nh-blog-v4 .nh-blog-search-form { grid-template-columns:minmax(0,1fr) 190px auto; }
  .nh-blog-v4 .nh-blog-grid { grid-template-columns:repeat(2,minmax(0,1fr)); }
}
@@media (max-width:650px) {
  body.nh-blog-v4 .nh-blog-hero__inner, body.nh-blog-v4 .nh-blog-shell { width:calc(100% - 32px); }
  .nh-blog-v4 .nh-blog-hero { padding:20px 0 92px; }
  .nh-blog-v4 .nh-blog-breadcrumb { margin-bottom:27px; }
  .nh-blog-v4 .nh-blog-hero h1 { font-size:clamp(2.5rem,10vw,3.3rem); margin:16px 0; }
  .nh-blog-v4 .nh-blog-hero p { font-size:14px; line-height:1.75; }
  .nh-blog-v4 .nh-blog-hero__cta { gap:13px 15px; }
  .nh-blog-v4 .nh-blog-hero__cta .nh-blog-button--primary { min-height:49px; }
  .nh-blog-v4 .nh-blog-search-form { margin-top:-52px; padding:18px; grid-template-columns:minmax(0,1fr) 110px; gap:10px; border-radius:20px; }
  .nh-blog-v4 .nh-blog-search-form__intro { margin-bottom:5px; }
  .nh-blog-v4 .nh-blog-search-form__input { grid-column:1/-1; }
  .nh-blog-v4 .nh-blog-search-form__category { grid-column:1; }
  .nh-blog-v4 .nh-blog-search-form > .nh-blog-button { grid-column:2; }
  .nh-blog-v4 .nh-blog-filters { grid-column:1/-1; }
  .nh-blog-v4 .nh-blog-filters > summary small { display:none; }
  .nh-blog-v4 .nh-blog-filters__panel { grid-template-columns:1fr 1fr; }
  .nh-blog-v4 .nh-blog-filters__panel label:first-child { grid-column:1/-1; }
  .nh-blog-v4 .nh-blog-filters__panel .nh-blog-button { grid-column:1/-1; }
  .nh-blog-v4 .nh-blog-grid { grid-template-columns:1fr; }
  .nh-blog-v4 .nh-blog-topic--featured { grid-column:auto; }
  .nh-blog-v4 .nh-blog-categories-header { margin-top:22px; }
  .nh-blog-v4 .nh-blog-section-head { align-items:flex-start; }
  .nh-blog-v4 .nh-blog-count { font-size:11px; }
  .nh-blog-v4 .nh-blog-empty { display:flex; flex-direction:column; align-items:flex-start; text-align:left; gap:0; padding:24px; min-height:0; }
  .nh-blog-v4 .nh-blog-empty__visual { height:155px; width:210px; align-self:center; }
  .nh-blog-v4 .nh-blog-empty__orb { width:130px; height:130px; }
  .nh-blog-v4 .nh-blog-empty__message--front { top:40px; left:35px; transform:rotate(-8deg) scale(.8); }
  .nh-blog-v4 .nh-blog-empty__message--back { top:18px; left:120px; transform:rotate(15deg) scale(.8); }
  .nh-blog-v4 .nh-blog-empty h3 { font-size:26px; }
  .nh-blog-v4 .nh-blog-aside { grid-template-columns:1fr; }
  .nh-blog-v4 .nh-blog-side-card--intro { padding:25px; }
}
@@media (max-width:380px) {
  body.nh-blog-v4 .nh-blog-hero__inner, body.nh-blog-v4 .nh-blog-shell { width:calc(100% - 24px); }
  .nh-blog-v4 .nh-blog-hero__eyebrow { font-size:9px; letter-spacing:.09em; }
  .nh-blog-v4 .nh-blog-hero h1 { font-size:2.28rem; }
  .nh-blog-v4 .nh-blog-hero__cta .nh-blog-button--primary { padding:12px 14px; }
  .nh-blog-v4 .nh-blog-search-form { padding:14px; }
  .nh-blog-v4 .nh-blog-search-form__intro span { font-size:11px; }
  .nh-blog-v4 .nh-blog-section-head { flex-direction:column; gap:10px; }
}
@@media (prefers-reduced-motion: reduce) {
  .nh-blog-v4 .nh-blog-hero__cta .nh-blog-button--primary,
  .nh-blog-v4 .nh-blog-topic { transition:none; }
}
    
/* nh-blog-hero-flex-fix */
body.nh-blog-v4 > .nh-blog-hero {
    flex-shrink: 0;
}
</style>
@endsection

@section('page_header')
    <section class="nh-blog-hero">
        <div class="nh-blog-hero__inner">
            <nav class="nh-blog-breadcrumb" aria-label="Навигация по разделам">
                <a href="{{ route('main.index') }}">Главная</a>
                <i class="bi bi-chevron-right" aria-hidden="true"></i>
                <span aria-current="page">Блог</span>
            </nav>

            <div class="nh-blog-hero__grid">
                <div class="nh-blog-hero__copy">
                    <div class="nh-blog-hero__eyebrow">
                        <span class="nh-blog-hero__eyebrow-dot"></span>
                        Пространство для профессионального диалога
                    </div>
                    <h1>Блог <span>и обсуждения</span></h1>
                    <p>Практические вопросы, профессиональный опыт и идеи, которыми стоит поделиться. Здесь каждому мнению найдётся место.</p>
                    <div class="nh-blog-hero__cta">
                        @auth
                            @if(auth()->user()->hasVerifiedEmail())
                                <a class="nh-blog-button nh-blog-button--primary" href="{{ route('main.blog.create') }}">
                                    <i class="bi bi-plus-lg" aria-hidden="true"></i> Создать тему
                                    <i class="bi bi-arrow-up-right" aria-hidden="true"></i>
                                </a>
                            @else
                                <span class="nh-blog-hero__verify"><i class="bi bi-envelope-check" aria-hidden="true"></i> Подтвердите email, чтобы публиковать темы</span>
                            @endif
                        @else
                            <button class="nh-blog-button nh-blog-button--primary" type="button" data-bs-toggle="modal" data-bs-target="#authorization-block">
                                <i class="bi bi-plus-lg" aria-hidden="true"></i> Создать тему
                                <i class="bi bi-arrow-up-right" aria-hidden="true"></i>
                            </button>
                        @endauth
                        <a class="nh-blog-hero__explore" href="#topics">Смотреть публикации <i class="bi bi-arrow-down" aria-hidden="true"></i></a>
                    </div>
                    @auth
                        @if(auth()->user()->hasRole('admins'))
                            <a class="nh-blog-hero__admin" href="{{ \App\Filament\Resources\TopicsCategoryResource::getUrl('index') }}"><i class="bi bi-sliders2" aria-hidden="true"></i> Управлять категориями</a>
                        @endif
                    @endauth
                </div>

                <div class="nh-blog-hero__visual" aria-hidden="true">
                    <div class="nh-blog-quote">
                        <div class="nh-blog-quote__top">
                            <span class="nh-blog-quote__tag"><i class="bi bi-chat-dots"></i> Норхнейм · сообщество</span>
                            <i class="bi bi-stars"></i>
                        </div>
                        <p>Хороший вопрос<br>может изменить<br><em>подход к делу.</em></p>
                        <div class="nh-blog-quote__bottom">
                            <div class="nh-blog-quote__marks"><span><i class="bi bi-lightbulb"></i></span><span><i class="bi bi-chat-left-text"></i></span><span><i class="bi bi-heart"></i></span></div>
                            <div><strong>Слушаем. Обсуждаем. Делимся.</strong><small>И делаем практику лучше вместе.</small></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
@endsection

@section('main')
    <div class="nh-blog-shell">
        @if(session('success'))
            <div class="nh-blog-notice nh-blog-notice--success" role="status"><i class="bi bi-check-circle" aria-hidden="true"></i> {{ session('success') }}</div>
        @endif

        <form class="nh-blog-search-form" method="get" action="{{ route('main.blog') }}" aria-label="Поиск по блогу">
            <div class="nh-blog-search-form__intro">
                <div class="nh-blog-search-form__intro-icon"><i class="bi bi-search" aria-hidden="true"></i></div>
                <div>
                    <strong>Найдите интересное</strong>
                    <span>Истории, темы и обсуждения сообщества</span>
                </div>
            </div>
            <div class="nh-blog-search-form__input">
                <i class="bi bi-search" aria-hidden="true"></i>
                <input type="search" name="search" value="{{ $search }}" maxlength="100"
                       placeholder="Название, вопрос или ключевые слова" aria-label="Поиск по темам">
            </div>
            <label class="nh-blog-search-form__category">
                <span class="visually-hidden">Категория</span>
                <select name="category">
                    <option value="">Все категории</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" @selected((int)$selectedCategoryId === (int)$category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="nh-blog-button nh-blog-button--primary"><i class="bi bi-search" aria-hidden="true"></i> Найти</button>

            <details class="nh-blog-filters" @if($author || $dateFrom || $dateTo || $sort !== 'latest') open @endif>
                <summary>
                    <span><i class="bi bi-sliders2" aria-hidden="true"></i> Дополнительные фильтры <small>Автор, дата и порядок публикаций</small></span>
                    <i class="bi bi-chevron-down" aria-hidden="true"></i>
                </summary>
                <div class="nh-blog-filters__panel">
                    <label>Автор <input type="text" name="author" maxlength="100" value="{{ $author }}" placeholder="Логин автора"></label>
                    <label>С даты <input type="date" name="date_from" value="{{ $dateFrom }}"></label>
                    <label>По дату <input type="date" name="date_to" value="{{ $dateTo }}"></label>
                    <label>Порядок <select name="sort">
                        <option value="latest" @selected($sort === 'latest')>Сначала новые</option>
                        <option value="oldest" @selected($sort === 'oldest')>Сначала старые</option>
                    </select></label>
                    <button type="submit" class="nh-blog-button nh-blog-button--primary">Применить</button>
                </div>
            </details>
        </form>

        <div class="nh-blog-categories-header">
            <div><span class="nh-blog-eyebrow">НАВИГАЦИЯ</span><strong>Выберите направление</strong></div>
        </div>
        <nav class="nh-blog-categories" aria-label="Категории блога">
            <a @class(['nh-blog-category', 'is-active' => !$selectedCategoryId]) href="{{ route('main.blog') }}"><i class="bi bi-grid" aria-hidden="true"></i> Все темы</a>
            @foreach($categories as $category)
                <a @class(['nh-blog-category', 'is-active' => (int)$selectedCategoryId === (int)$category->id])
                   href="{{ route('main.blog.category', ['category_id' => $category->id] + request()->except('category', 'page')) }}">{{ $category->name }}</a>
            @endforeach
        </nav>

        <div class="nh-blog-content-grid" id="topics">
            <section class="nh-blog-stream" aria-labelledby="nh-blog-posts-title">
                <div class="nh-blog-section-head">
                    <div>
                        <span class="nh-blog-eyebrow">ЛЕНТА СООБЩЕСТВА</span>
                        <h2 id="nh-blog-posts-title">{{ $selectedCategory?->name ?? 'Последние темы' }}</h2>
                    </div>
                    <span class="nh-blog-count"><i class="bi bi-journal-text" aria-hidden="true"></i> Найдено тем: {{ $topics->total() }}</span>
                </div>

                @if($topics->isNotEmpty())
                    <div class="nh-blog-grid">
                        @foreach($topics as $topic)
                            <article @class(['nh-blog-topic', 'nh-blog-topic--featured' => $loop->first])>
                                <div class="nh-blog-topic__top">
                                    <span class="nh-blog-topic__category"><i class="bi bi-bookmark" aria-hidden="true"></i> {{ $topic->topics_category?->name ?? 'Без категории' }}</span>
                                    <span class="nh-blog-topic__date"><i class="bi bi-calendar3" aria-hidden="true"></i> {{ $topic->created_at }}</span>
                                </div>
                                @php($topicThumbnail = $topic->getFirstMedia('blog_cover') ?: $topic->getFirstMedia('blog_gallery'))
                                @if($topicThumbnail)
                                    <a class="nh-blog-topic__cover" href="{{ route('main.blog.topic', $topic->id) }}" aria-label="Открыть тему: {{ $topic->name }}">
                                        <img src="{{ $topicThumbnail->getUrl() }}" alt="Изображение к теме: {{ $topic->name }}" loading="lazy" decoding="async">
                                    </a>
                                @endif
                                <h3><a href="{{ route('main.blog.topic', $topic->id) }}">{{ $topic->name }}</a></h3>
                                <p>{{ \Illuminate\Support\Str::limit(strip_tags($topic->description), 185) }}</p>
                                <div class="nh-blog-topic__signals" aria-label="Рейтинг публикации и количество комментариев">
                                    <span><i class="bi bi-star-fill" aria-hidden="true"></i> {{ (int) $topic->ratings_count ? number_format((float) $topic->average_stars, 1, ',', ' ') . ' / 5 · ' . $topic->ratings_count : 'Нет оценок' }}</span>
                                    <span><i class="bi bi-chat-dots" aria-hidden="true"></i> {{ $topic->visible_comments_count }} комментариев</span>
                                </div>
                                <div class="nh-blog-topic__bottom">
                                    <span class="nh-blog-topic__author"><i class="bi bi-person-circle" aria-hidden="true"></i> {{ $topic->user?->login ?? 'Редакция' }}</span>
                                    <a class="nh-blog-topic__read" href="{{ route('main.blog.topic', $topic->id) }}">Читать тему <i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>
                                </div>
                            </article>
                        @endforeach
                    </div>
                    <div class="nh-blog-pagination">{{ $topics->links('pagination::bootstrap-5') }}</div>
                @else
                    <div class="nh-blog-empty">
                        <div class="nh-blog-empty__visual" aria-hidden="true">
                            <div class="nh-blog-empty__orb"></div>
                            <div class="nh-blog-empty__message nh-blog-empty__message--front"><i class="bi bi-chat-quote"></i><span></span><span></span><span></span></div>
                            <div class="nh-blog-empty__message nh-blog-empty__message--back"><i class="bi bi-stars"></i></div>
                        </div>
                        <div class="nh-blog-empty__copy">
                            <span class="nh-blog-eyebrow">{{ $search || $selectedCategoryId || $author || $dateFrom || $dateTo ? 'ПОИСК ЗАВЕРШЁН' : 'ПЕРВАЯ СТРАНИЦА' }}</span>
                            <h3>{{ $search || $selectedCategoryId || $author || $dateFrom || $dateTo ? 'Пока ничего не нашлось' : 'У каждой истории есть начало.' }}</h3>
                            <p>{{ $search || $selectedCategoryId || $author || $dateFrom || $dateTo ? 'Попробуйте другие слова, категорию или даты — интересная тема может быть рядом.' : 'Станьте первым автором сообщества. Задайте вопрос, поделитесь наблюдением или расскажите о полезном опыте.' }}</p>
                            <div class="nh-blog-empty__actions">
                                @if($search || $selectedCategoryId || $author || $dateFrom || $dateTo)
                                    <a class="nh-blog-button nh-blog-button--light" href="{{ route('main.blog') }}"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Сбросить фильтры</a>
                                @endif
                                @auth
                                    @if(auth()->user()->hasVerifiedEmail())
                                        <a class="nh-blog-button nh-blog-button--primary" href="{{ route('main.blog.create') }}"><i class="bi bi-plus-lg" aria-hidden="true"></i> Создать первую тему</a>
                                    @endif
                                @else
                                    <button class="nh-blog-button nh-blog-button--primary" type="button" data-bs-toggle="modal" data-bs-target="#authorization-block"><i class="bi bi-plus-lg" aria-hidden="true"></i> Создать первую тему</button>
                                @endauth
                            </div>
                        </div>
                    </div>
                @endif
            </section>

            <aside class="nh-blog-aside" aria-label="О сообществе">
                <div class="nh-blog-side-card nh-blog-side-card--intro">
                    <span class="nh-blog-side-card__overline"><i class="bi bi-stars" aria-hidden="true"></i> ОБЩЕНИЕ ПО ДЕЛУ</span>
                    <h3>Здесь ценят <em>ваш опыт.</em></h3>
                    <p>Хорошие обсуждения помогают находить идеи, видеть другие подходы и обмениваться знаниями.</p>
                    <div class="nh-blog-side-steps">
                        <div><span>01</span><strong>Поделитесь наблюдением</strong></div>
                        <div><span>02</span><strong>Задайте вопрос коллегам</strong></div>
                        <div><span>03</span><strong>Продолжайте диалог</strong></div>
                    </div>
                </div>
                <div class="nh-blog-side-card nh-blog-side-card--safe">
                    <i class="bi bi-shield-check" aria-hidden="true"></i>
                    <div><strong>Бережно к данным</strong><p>Публикуйте опыт и идеи без персональных и медицинских данных пациентов.</p></div>
                </div>
            </aside>
        </div>
    </div>
@endsection
