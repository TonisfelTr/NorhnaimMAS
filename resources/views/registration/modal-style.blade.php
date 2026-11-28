<style>
#authorization-block {
    --nr-ink: #19372d;
    --nr-muted: #52665b;
    --nr-accent: #245c46;
    --nr-line: #d4ded4;
    --nr-wash: #f1f5ed;
    --nr-paper: #fffefb;
    --bs-modal-zindex: 1120;
    z-index: 1120;
    color: var(--nr-ink);
}
body.nr-auth-open > .modal-backdrop,
#authorization-block.show ~ .modal-backdrop {
    --bs-backdrop-zindex: 1110;
    z-index: 1110;
    background-color: #10231e;
}
body.nr-auth-open > .modal-backdrop.show,
#authorization-block.show ~ .modal-backdrop.show { opacity: .59; }
#authorization-block .modal-content {
    padding: 0; border: 1px solid rgba(31,59,45,.18); border-radius: 20px;
    background: var(--nr-paper); box-shadow: 0 24px 90px rgba(12,28,20,.28);
}
#authorization-block[data-nr-mode="register"] .modal-dialog { width: calc(100% - 48px); max-width: 984px; margin-left: auto; margin-right: auto; }
#authorization-block .nr-header {
    display: flex; align-items: center; flex-wrap: nowrap; flex-shrink: 0;
    padding: 15px 24px; background: var(--nr-paper); text-align: left;
    border: 0; border-bottom: 1px solid var(--nr-line) !important;
}
#authorization-block .nr-brand { display: flex; align-items: center; min-width: 0; }
#authorization-block .nr-brand img { display: block; width: 34px; height: 38px; object-fit: contain; margin-right: 10px; }
#authorization-block .nr-wordmark { margin-bottom: 2px; font-size: 10px; font-weight: 700; letter-spacing: .11em; line-height: 1.2; text-transform: uppercase; color: var(--nr-muted); }
#authorization-block .nr-brand .modal-title { margin: 0; font-size: 18px; font-weight: 650; line-height: 1.2; letter-spacing: -.035em; }
#authorization-block .nr-tabs { display: inline-flex; padding: 3px; margin-left: auto; background: #edf1e9; border-radius: 10px; }
#authorization-block .nr-tabs button { border: 0; border-radius: 7px; padding: 5px 13px; font-family: inherit; font-size: 13px; line-height: 20px; font-weight: 600; background: transparent; color: var(--nr-muted); cursor: pointer; }
#authorization-block .nr-tabs [aria-pressed="true"] { color: var(--nr-ink); background: #fff; box-shadow: 0 1px 4px #24392e22; }
#authorization-block .nr-close { box-sizing: content-box; width: 12px; height: 12px; margin: 0 0 0 12px; padding: 10px; background-size: 12px; opacity: .8; border: 1px solid #dae1d8; border-radius: 50%; }
#authorization-block .nr-close:hover { background-color: var(--nr-wash); }
#authorization-block .nr-brand + .nr-close { margin-left: auto; }
#authorization-block[data-nr-mode="register"] .modal-body { padding: 0 !important; overflow-x: hidden; }
#authorization-block[data-nr-mode="register"] .modal-body > .alert { margin: 12px 20px; }
#authorization-block .nr-registration {
    display: grid; grid-template-columns: 28% minmax(0,1fr); min-height: 492px;
    font-size: 14px; line-height: 1.45; text-align: left;
}
#authorization-block .nr-registration, #authorization-block .nr-registration * { box-sizing: border-box; }
#authorization-block .nr-registration [hidden] { display: none !important; }
#authorization-block .nr-rail {
    position: relative; overflow: hidden; isolation: isolate; padding: 35px 26px 90px;
    background: #183e33; color: #fbf9ee;
}
#authorization-block .nr-rail::before {
    content: ""; position: absolute; z-index: -1; right: 0; bottom: 0; left: 0; height: 55%; min-height: 135px;
    background-image: linear-gradient(to bottom, #183e33 0%, rgba(24,62,51,.78) 31%, rgba(19,47,38,.22) 94%),
                      url("{{ asset('assets/images/home/nordic-clinic.jpg') }}");
    background-position: center, center bottom; background-size: cover; background-repeat: no-repeat; pointer-events: none;
}
#authorization-block .nr-rail-inner { position: relative; }
#authorization-block .nr-rail-kicker { margin: 0 0 12px; color: #d6e2ca; font-size: 11px; font-weight: 650; line-height: 1.3; letter-spacing: .12em; text-transform: uppercase; }
#authorization-block .nr-rail-title { padding: 0; margin: 0 0 28px; color: #fffdf4; font-family: Georgia, "Times New Roman", serif; font-weight: 400; font-size: clamp(29px, 3.3vw, 42px); line-height: 1.07; letter-spacing: -.035em; text-wrap: balance; }
#authorization-block .nr-progress { display: grid; list-style: none; margin: 0; padding: 0; gap: 0; }
#authorization-block .nr-progress li { position: relative; display: flex; align-items: center; min-height: 37px; color: #dbe6db; font-size: 13px; font-weight: 500; line-height: 1.25; }
#authorization-block .nr-progress-label { margin-left: 11px; }
#authorization-block .nr-progress li::before { position: absolute; content: ""; left: 11px; top: 0; height: 100%; width: 1px; background: #7a9788; }
#authorization-block .nr-progress li:first-child::before { top: 50%; height: 50%; }
#authorization-block .nr-progress li:last-child::before { height: 50%; }
#authorization-block .nr-progress-dot { position: relative; z-index: 1; display: grid; place-items: center; flex: 0 0 24px; height: 24px; border-radius: 50%; border: 1px solid #95ac9d; color: #dae5d9; background: #234536; font: 600 12px/1 system-ui, sans-serif; font-variant-numeric: tabular-nums; }
#authorization-block .nr-progress [aria-current="step"] { font-weight: 700; color: #fffef7; }
#authorization-block .nr-progress [aria-current="step"] .nr-progress-dot { border-color: #d7e8bf; background: #d7e8bf; color: #163d2c; box-shadow: 0 0 0 3px #163a2c; }
#authorization-block .nr-progress .is-complete .nr-progress-dot { color: transparent; border-color: #c4d9b1; background: #436348; }
#authorization-block .nr-progress .is-complete .nr-progress-dot::after, #authorization-block .nr-role input:checked + .nr-role-face .nr-selected-mark::after {
    content: ""; position: absolute; width: 5px; height: 9px; margin-top: -2px; border: solid #fff; border-width: 0 1.6px 1.6px 0; transform: rotate(45deg);
}
#authorization-block .nr-mobile-progress { display: none; }
#authorization-block .nr-content { display: flex; flex-direction: column; min-width: 0; padding: 30px clamp(24px,3.6vw,43px) 25px; }
#authorization-block .nr-section, #authorization-block .nr-role-picker, #authorization-block .nr-credentials { float: none; width: 100%; min-width: 0; padding: 0; margin: 0; border: 0; }
#authorization-block .nr-section .nr-step-title, #authorization-block .nr-role-picker legend, #authorization-block .nr-step-title {
    float: none; display: block; width: 100%; padding: 0; margin: 0 0 20px;
    color: #1c382d; font-family: Georgia, "Times New Roman", serif; font-size: clamp(28px,3.1vw,38px); font-weight: 400;
    letter-spacing: -.04em; line-height: 1.12; text-wrap: balance;
}
#authorization-block .nr-step-title:focus { outline: 0; }
#authorization-block .nr-roles { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 9px; }
#authorization-block .nr-role { display: block; position: relative; min-width: 0; margin: 0; cursor: pointer; }
#authorization-block .nr-role > input { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0,0,0,0); clip-path: inset(50%); white-space: nowrap; }
#authorization-block .nr-role-face { display: grid; grid-template-columns: 37px minmax(0,1fr) 15px; align-items: center; gap: 9px; height: 100%; min-height: 73px; padding: 10px 11px; border: 1px solid #d3ddd1; border-radius: 12px; color: var(--nr-ink); background: #fff; }
#authorization-block .nr-role-icon { display: grid; place-items: center; width: 37px; height: 37px; border-radius: 11px; background: #f0f3eb; color: #476348; }
#authorization-block .nr-role-icon svg { display: block; width: 23px; height: 23px; }
#authorization-block .nr-role-copy { display: grid; min-width: 0; gap: 3px; }
#authorization-block .nr-role-copy strong { font-size: 15px; font-weight: 650; line-height: 1.2; letter-spacing: -.018em; }
#authorization-block .nr-role-copy small { color: var(--nr-muted); font-size: 12px; line-height: 1.25; }
#authorization-block .nr-selected-mark { display: grid; place-items: center; position: relative; width: 15px; height: 15px; border: 1px solid #b2c0b2; border-radius: 50%; }
#authorization-block .nr-role:hover .nr-role-face { border-color: #94ac92; background: #fafbf7; }
#authorization-block .nr-role > input:checked + .nr-role-face { border-color: #35684d; background: #eff5e8; box-shadow: inset 0 0 0 1px #35684d; }
#authorization-block .nr-role input:checked + .nr-role-face .nr-role-icon { color: #fff; background: #275940; }
#authorization-block .nr-role input:checked + .nr-role-face .nr-selected-mark { border-color: #2c6245; background: #2c6245; }
#authorization-block .nr-role input:focus + .nr-role-face { outline: 3px solid #39946f; outline-offset: 2px; }
#authorization-block .nr-role input:focus:not(:focus-visible) + .nr-role-face { outline: 0; }
#authorization-block button:focus-visible, #authorization-block a:focus-visible, #authorization-block .nr-consent input:focus-visible { outline: 3px solid #398468; outline-offset: 2px; }
#authorization-block .nr-role-note { position: relative; margin: 16px 0 0; padding: 0 0 0 12px; border-left: 2px solid #99b587; max-width: 62ch; color: var(--nr-muted); font-size: 13px; line-height: 1.45; }
#authorization-block .nr-role-note:empty { display: none; }
#authorization-block .nr-credentials { margin-top: 17px; }
#authorization-block .nr-credentials > legend.visually-hidden { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; }
#authorization-block .nr-grid { display: grid; grid-template-columns: repeat(2,minmax(0,1fr)); gap: 17px 15px; }
#authorization-block .nr-span { grid-column: 1/-1; }
#authorization-block .nr-stack, #authorization-block .nr-field { display: grid; gap: 15px; }
#authorization-block .nr-field { align-content: start; gap: 7px; min-width: 0; }
#authorization-block .nr-field label { margin: 0; color: #344c3d; font-size: 13px; line-height: 1.4; font-weight: 600; }
#authorization-block .nr-field .form-control, #authorization-block .nr-field .form-select {
    width: 100%; min-width: 0; min-height: 44px; margin: 0; padding: 9px 12px; border: 1px solid #b9c8b9; border-radius: 8px;
    background-color: white; box-shadow: none; color: var(--nr-ink); font: inherit; font-size: 15px; line-height: 1.4;
}
#authorization-block .nr-field .form-select { padding-right: 35px; text-overflow: ellipsis; }
#authorization-block .nr-field input::placeholder { color: #6a796d; opacity: 1; }
#authorization-block .nr-field :is(input,select):focus { outline: 0; border-color: var(--nr-accent); box-shadow: 0 0 0 3px #296e461d; }
#authorization-block .nr-field [aria-invalid="true"] { border-color: #ae3c38; }
#authorization-block .nr-error { margin: 0; color: #a02d29; font-size: 12px; }
#authorization-block .nr-hint, #authorization-block .nr-status { color: var(--nr-muted); font-size: 13px; line-height: 1.5; }
#authorization-block .nr-hint { margin: 0 0 16px; }
#authorization-block .nr-status span:not(:empty), #authorization-block .nr-status button { display: inline-block; margin: 8px 8px 0 0; }
#authorization-block .nr-consent { display: flex; align-items: flex-start; margin: 18px 0 0; font-size: 13px; line-height: 1.45; color: #415747; cursor: pointer; }
#authorization-block .nr-consent input { width: 17px; height: 17px; flex-shrink: 0; margin: 0 9px 0 0; accent-color: var(--nr-accent); }
#authorization-block .nr-consent a { color: #24583b; text-decoration: underline; text-underline-offset: 2px; }
#authorization-block .nr-step-actions { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-top: auto; padding-top: 20px; }
#authorization-block .nr-primary, #authorization-block .nr-back { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; margin: 0; padding: 9px 18px; border: 1px solid transparent; border-radius: 9px; font: inherit; font-weight: 650; cursor: pointer; }
#authorization-block .nr-primary { margin-left: auto; background: #25563d; color: #fff; }
#authorization-block .nr-primary:hover { background: #18432d; }
#authorization-block .nr-back span[aria-hidden="true"] { margin-right: 8px; }
#authorization-block .nr-primary span[aria-hidden="true"] { margin-left: 8px; font-size: 18px; line-height: 1; }
#authorization-block .nr-back { color: #40583e; background: transparent; border-color: #d2ddcd; }
#authorization-block .nr-back:hover { background: #f0f4eb; }
#authorization-block .nr-link { min-height: 34px; padding: 3px 0; border: 0; background: none; color: #27583c; font: inherit; font-size: 13px; font-weight: 650; cursor: pointer; }
#authorization-block .nr-link:hover { text-decoration: underline; text-underline-offset: 3px; }
@media (max-width: 850px) and (min-width: 701px) {
    #authorization-block[data-nr-mode="register"] .modal-dialog { width: calc(100% - 28px); }
    #authorization-block .nr-registration { grid-template-columns: 24% minmax(0,1fr); }
    #authorization-block .nr-rail { padding-left: 18px; padding-right: 14px; }
    #authorization-block .nr-role-face { gap: 6px; grid-template-columns: 30px minmax(0,1fr) 15px; }
    #authorization-block .nr-role-icon { width: 30px; height: 32px; }
}
@media (max-width: 700px) {
    #authorization-block[data-nr-mode="register"] .modal-dialog { width: calc(100% - 20px); max-width: 580px; }
    #authorization-block .nr-registration { display: block; min-height: 0; }
    #authorization-block .nr-rail { padding: 10px 20px; }
    #authorization-block .nr-rail::before, #authorization-block .nr-rail-title, #authorization-block .nr-progress { display: none; }
    #authorization-block .nr-rail-inner { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    #authorization-block .nr-rail-kicker { margin: 0; font-size: 10px; }
    #authorization-block .nr-mobile-progress { display: block; margin: 0; color: #f5f7ee; font-size: 12px; line-height: 1.3; font-weight: 600; }
    #authorization-block .nr-content { padding: 24px 20px 21px; }
    #authorization-block .nr-step-actions { margin-top: 20px; padding-top: 14px; border-top: 1px solid var(--nr-line); }
    #authorization-block .nr-field .form-control, #authorization-block .nr-field .form-select { font-size: 16px; }
}
@media (max-width: 575px) {
    #authorization-block .modal-content { border-radius: 15px; }
    #authorization-block .nr-header { padding: 11px 14px; }
    #authorization-block .nr-brand img { width: 25px; height: 30px; margin-right: 6px; }
    #authorization-block .nr-wordmark { font-size: 8px; }
    #authorization-block .nr-brand .modal-title { font-size: 15px; }
    #authorization-block .nr-tabs { padding: 2px; }
    #authorization-block .nr-tabs button { font-size: 12px; padding: 4px 7px; }
    #authorization-block .nr-close { margin-left: 6px; padding: 7px; width: 10px; height: 10px; background-size: 10px; }
}
@media (max-width: 500px) {
    #authorization-block .nr-rail { padding: 8px 16px; }
    #authorization-block .nr-content { padding: 19px 16px 17px; }
    #authorization-block .nr-section .nr-step-title { margin-bottom: 16px; font-size: 27px; }
    #authorization-block .nr-role-face { position: relative; display: flex; flex-direction: column; align-items: flex-start; min-height: 88px; padding: 10px 11px; }
    #authorization-block .nr-role-copy { gap: 4px; }
    #authorization-block .nr-role-icon { margin-bottom: 7px; width: 29px; height: 29px; border-radius: 8px; }
    #authorization-block .nr-role-icon svg { width: 19px; height: 19px; }
    #authorization-block .nr-role-copy strong { font-size: 14px; }
    #authorization-block .nr-role-copy small { font-size: 11.5px; }
    #authorization-block .nr-selected-mark { position: absolute; top: 12px; right: 11px; }
    #authorization-block .nr-grid { grid-template-columns: minmax(0,1fr); gap: 12px; }
    #authorization-block .nr-role-note { font-size: 12px; }
}
@media (max-width: 365px) {
    #authorization-block .nr-step-actions { flex-direction: column-reverse; align-items: stretch; gap: 0; }
    #authorization-block .nr-step-actions .nr-primary { margin: 0; }
    #authorization-block .nr-step-actions .nr-back { margin-top: 6px; }
}
@media (max-width: 359px) {
    #authorization-block[data-nr-mode="register"] .modal-dialog { width: calc(100% - 12px); }
    #authorization-block .nr-header { padding: 10px; }
    #authorization-block .nr-tabs button { padding-left: 5px; padding-right: 5px; }
    #authorization-block .nr-content { padding-left: 13px; padding-right: 13px; }
}
</style>
