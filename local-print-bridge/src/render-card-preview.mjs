import { writeFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'
import { buildLabelHtml } from './label.mjs'

// All values here are synthetic. Render the actual print template at the same
// scale as the card, so its 30 x 15 mm footprint is accurately represented.
const root = new URL('../', import.meta.url)
const sample = buildLabelHtml([{ card_prefix: '01234567' }])
await writeFile(new URL('label-sample-30x15-preview.html', root), sample)

// Card front artwork is static preview markup. Values (QR target, card number
// and barcode) are placeholders and must be replaced by real factory artwork.
const baseStyle = `
  :root { color-scheme: light; --green:#315e4b; --deep:#234b3c; --cream:#f7f5ee; --gold:#b48a50; --ink:#26352e; --muted:#758477; }
  * { box-sizing: border-box; }
  body { margin:0; padding:40px; background:#eef0ea; color:var(--ink); font-family:"Microsoft YaHei","Noto Sans SC",Arial,sans-serif; }
  .wrap { width:900px; margin:0 auto; }
  .head { display:flex; align-items:flex-end; justify-content:space-between; margin-bottom:22px; }
  .head h1 { margin:0 0 6px; font-size:24px; color:#2b4234; letter-spacing:.02em; }
  .head p { margin:0; color:#7f8b80; font-size:13px; line-height:1.7; }
  .spec { padding:8px 12px; border:1px solid #dfe6db; border-radius:999px; background:#fff; color:#6f7e70; font-size:12px; white-space:nowrap; }
  .cards { display:grid; gap:30px; align-items:start; }
  .card-wrap { display:grid; gap:14px; }
  .caption { display:flex; align-items:center; gap:8px; color:#5f705f; font-size:13px; }
  .caption b { color:#2f4b39; font-size:14px; }
  .caption span { color:#93a094; }
  .card { position:relative; width:856px; height:540px; overflow:hidden; border-radius:28px; box-shadow:0 22px 54px rgba(31,57,42,.17), 0 3px 8px rgba(31,57,42,.08); }

  /* ---------- 正面 ---------- */
  .front { background:linear-gradient(132deg,#1f4637 0%,#2c5845 48%,#3c6a52 100%); color:#f8f3e8; }
  .front::before { position:absolute; width:720px; height:720px; right:-250px; bottom:-390px; border:1px solid rgba(226,205,166,.22); border-radius:50%; content:""; }
  .front::after { position:absolute; width:560px; height:560px; right:-180px; bottom:-320px; border:1px solid rgba(226,205,166,.16); border-radius:50%; content:""; }
  .front-frame { position:absolute; inset:18px; border:1px solid rgba(218,195,151,.52); border-radius:18px; pointer-events:none; }
  .front-frame::after { position:absolute; inset:7px; border:1px solid rgba(218,195,151,.18); border-radius:12px; content:""; }
  .front-brand { position:absolute; top:45px; left:48px; display:flex; align-items:center; gap:16px; }
  .brand-diamond { width:20px; height:20px; background:#cfb07a; transform:rotate(45deg); box-shadow:0 0 0 5px rgba(207,176,122,.13); }
  .brand-name { display:flex; align-items:baseline; gap:12px; }
  .brand-name strong { font-family:"Songti SC","STSong","SimSun",serif; font-size:38px; font-weight:700; letter-spacing:8px; }
  .brand-name small { color:#cdb585; font-size:15px; font-weight:700; letter-spacing:5px; }
  .front-type { position:absolute; top:54px; right:52px; color:rgba(245,236,219,.65); font-size:13px; letter-spacing:5px; }
  .front-copy { position:absolute; top:178px; left:50px; z-index:2; }
  .front-copy .eyebrow { display:block; color:#cdb585; font-size:12px; letter-spacing:4px; }
  .front-copy h1 { margin:15px 0 13px; font-family:"Songti SC","STSong","SimSun",serif; font-size:76px; font-weight:600; letter-spacing:13px; line-height:1.1; }
  .front-copy p { margin:0; color:rgba(247,241,228,.82); font-family:"Songti SC","STSong","SimSun",serif; font-size:24px; letter-spacing:5px; }
  .front-copy .gold-line { width:66px; height:2px; margin-top:20px; background:#c8a66d; opacity:.9; }
  .gift-art { position:absolute; top:110px; right:48px; width:320px; height:320px; color:rgba(224,200,158,.62); }
  .front-entry { position:absolute; left:48px; bottom:45px; display:flex; align-items:center; gap:16px; }
  .qr-tile { display:grid; width:134px; height:134px; place-items:center; border-radius:12px; background:#fff; box-shadow:0 8px 22px rgba(10,30,20,.18); }
  .qr-tile img { width:112px; height:112px; display:block; }
  .entry-copy { display:grid; gap:7px; }
  .entry-copy strong { color:#f8f3e8; font-size:18px; font-weight:600; letter-spacing:1px; }
  .entry-copy span { color:rgba(239,233,218,.68); font-size:13px; letter-spacing:.5px; }
  .entry-copy small { color:#c9ad79; font-size:11px; letter-spacing:1px; }
  .front-note { position:absolute; right:52px; bottom:50px; color:rgba(235,226,208,.56); font-family:"Songti SC","STSong","SimSun",serif; font-size:14px; letter-spacing:3px; writing-mode:vertical-rl; }

  /* ---------- 背面 ---------- */
  .back { background:linear-gradient(160deg,#fbfaf5 0%,#f4f2e9 100%); color:#2e4436; }
  .back::before { position:absolute; width:500px; height:500px; right:-250px; top:-260px; border:1px solid rgba(49,94,75,.10); border-radius:50%; content:""; }
  .back::after { position:absolute; width:380px; height:380px; right:-190px; top:-200px; border:1px solid rgba(180,138,80,.13); border-radius:50%; content:""; }
  .back-frame { position:absolute; inset:16px; border:1px solid #dce3d8; border-radius:20px; pointer-events:none; }
  .back-brand { position:absolute; top:42px; left:44px; right:44px; display:flex; align-items:center; gap:11px; }
  .back-brand .brand-diamond { width:12px; height:12px; background:#b48a50; box-shadow:none; }
  .back-brand strong { color:#315e4b; font-family:"Songti SC","STSong","SimSun",serif; font-size:22px; letter-spacing:4px; }
  .back-brand small { color:#8c9a8b; font-size:10px; letter-spacing:2px; }
  .back-brand .back-type { margin-left:auto; color:#839183; font-size:12px; letter-spacing:2px; }
  .legal { position:absolute; left:44px; right:44px; bottom:27px; color:#909c8f; font-size:10.5px; line-height:1.55; }
  .legal b { color:#6f806f; font-weight:600; }
  .foot { margin-top:20px; color:#8b978b; font-size:11px; line-height:1.7; }
`

const front = `<div class="card front">
        <div class="front-frame"></div>
        <div class="front-brand"><span class="brand-diamond"></span><span class="brand-name"><strong>礼遇</strong><small>LIYU</small></span></div>
        <div class="front-type">GIFT CARD</div>
        <div class="front-copy">
          <span class="eyebrow">A GIFT OF THOUGHT</span>
          <h1>礼品卡</h1>
          <p>让心意，美好抵达</p>
          <div class="gold-line"></div>
        </div>
        <svg class="gift-art" viewBox="0 0 320 320" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
          <rect x="66" y="134" width="188" height="138" rx="12"/>
          <rect x="55" y="102" width="210" height="42" rx="7"/>
          <path d="M160 102v170"/>
          <path d="M160 102c-45 0-73-19-73-43 0-19 16-30 33-30 30 0 40 33 40 73Z"/>
          <path d="M160 102c45 0 73-19 73-43 0-19-16-30-33-30-30 0-40 33-40 73Z"/>
          <path d="M89 218h142" opacity=".45"/>
          <path d="M190 52c17-15 37-10 37 7 0 16-24 20-38 20" opacity=".5"/>
        </svg>
        <div class="front-entry">
          <div class="qr-tile"><img src="./card-qr-example.svg" alt="兑换入口二维码示例"></div>
          <div class="entry-copy">
            <strong>扫码进入兑换页面</strong>
            <span>输入 16 位卡号与 8 位卡密</span>
            <small>gift.example.com/redeem</small>
          </div>
        </div>
        <div class="front-note">心意之礼 · 如约而至</div>
      </div>`

// Visual placeholder only: production must use the real suffix barcode.
let x = 12
const bars = Array.from({ length: 62 }, (_, i) => {
  const width = [2, 1, 3, 1, 2, 4, 1][i % 7]
  const bar = i % 2 === 0 ? `<rect x="${x}" y="0" width="${width}" height="42"/>` : ''
  x += width
  return bar
}).join('')
const barcode = `<svg viewBox="0 0 ${x + 12} 42" preserveAspectRatio="none" aria-label="工厂后八位条码占位图">${bars}</svg>`

const html = `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>礼遇礼品卡 · 30 × 15 mm 标签效果</title><style>${baseStyle}
body{padding:38px 32px 32px}.wrap{width:1000px}.head{align-items:center}.head h1{font-size:26px}.head p{font-size:13px}.cards{gap:24px}.card-wrap{gap:10px}.card{width:856px;height:540px;margin:0 auto}.caption{margin-left:72px}.head .spec{font-size:11px}.back-main{display:block;inset:0}.back-brand{top:40px}.back-frame{inset:18px}.back-title{position:absolute;left:46px;top:96px;margin:0;font:700 27px "SimSun",serif;letter-spacing:3px}.back-guide{position:absolute;left:46px;right:46px;top:142px;display:flex;gap:32px;color:#748475;font-size:12px;line-height:1.8}.back-guide b{color:#315e4b;font-weight:600}.number-heading{position:absolute;left:46px;top:198px;color:#8d998c;font-size:11px;letter-spacing:2px}.prefix-slot{position:absolute;left:46px;top:226px;width:300px;height:150px;outline:1px dashed #c6b386;outline-offset:3px;background:white;box-shadow:0 5px 15px #314c370c;overflow:hidden}.prefix-slot iframe{display:block;width:113.385827px;height:56.692913px;border:0;transform:scale(2.6458333333);transform-origin:top left}.suffix-heading{position:absolute;left:382px;top:250px;color:#68766b;font-size:14px}.suffix{position:absolute;left:382px;top:292px;color:#26372d;font:700 42px/1.05 "Courier New",monospace;letter-spacing:1px;white-space:nowrap}.suffix-barcode{position:absolute;left:382px;top:343px;width:235px;height:29px;color:#26372d}.suffix-barcode svg{width:100%;height:100%;fill:currentColor}.number-note{position:absolute;left:46px;top:383px;color:#889685;font-size:10px;letter-spacing:.3px}.scratch-title{position:absolute;left:46px;top:410px;color:#657762;font-size:11px}.scratch{position:absolute;left:46px;top:432px;width:300px;height:46px;display:flex;align-items:center;justify-content:center;border:1px solid #b7bbb7;border-radius:3px;background:repeating-linear-gradient(125deg,#c5c9c7 0,#e0e2df 1px,#ced2cf 3px,#d8dbd8 6px);color:#6e7770;font-size:13px;letter-spacing:3px}.scratch-note{position:absolute;left:382px;top:431px;color:#81907e;font-size:11px;line-height:1.9}.legal{bottom:23px;left:46px;font-size:9px}.legend{margin:22px 72px 0;display:flex;gap:12px;flex-wrap:wrap}.legend span{padding:8px 12px;border:1px solid #dce4d7;border-radius:8px;background:#f8faf5;font-size:11px;color:#60745e}.foot{margin:16px 72px 0;font-size:10px}.extra{position:absolute;right:46px;top:245px;writing-mode:vertical-rl;font:15px "SimSun",serif;letter-spacing:5px;color:#b2bba9}
</style></head><body><main class="wrap"><header class="head"><div><h1>礼遇 · 新版礼品卡</h1><p>门店只贴前八位，工厂后八位与刮刮卡密各自保留。</p></div><span class="spec">卡片 85.6 × 54 mm · 标签 30 × 15 mm</span></header><div class="cards"><section class="card-wrap"><div class="caption"><b>正面</b><span>品牌与兑换入口</span></div>${front}</section><section class="card-wrap"><div class="caption"><b>背面</b><span>前八位标签 + 工厂后八位 + 独立刮刮层</span></div><div class="card back"><div class="back-frame"></div><div class="back-brand"><span class="brand-diamond"></span><strong>礼遇</strong><small>LIYU</small><span class="back-type">礼品卡 · 使用说明</span></div><h2 class="back-title">一份心意，美好开启</h2><div class="back-guide"><span><b>01 扫码进入兑换</b><br>扫描正面二维码，进入领取页面</span><span><b>02 填写完整卡号</b><br>标签前八位 + 卡面后八位</span><span><b>03 刮开输入卡密</b><br>填写八位卡密，选择领取方式</span></div><div class="number-heading">礼品卡编号 · 从左至右共十六位</div><div class="prefix-slot"><iframe src="./label-sample-30x15-preview.html" title="实际 30 × 15 mm 前八位标签" scrolling="no"></iframe></div><div class="suffix-heading">礼品卡编号后八位</div><div class="suffix">8901 2345</div><div class="suffix-barcode">${barcode}</div><div class="number-note">示例完整卡号：0123 4567 8901 2345</div><div class="scratch-title">八位数字卡密 · 工厂印刷后覆盖刮刮层</div><div class="scratch">请刮开此涂层</div><div class="scratch-note">卡密仅在刮层下<br>门店贴标不覆盖工厂编号与刮刮层</div><span class="extra">心意之礼 · 如约而至</span><div class="legal">请保持刮刮层完整并妥善保管卡片。刮开后请勿向他人展示或转发卡密。</div></div></section></div><div class="legend"><span>门店贴标 30 × 15 mm</span><span>后八位与条码由工厂印刷</span><span>卡密独立覆盖刮刮层</span></div><p class="foot">等比例排版效果，已放大展示。卡号为示例；二维码、网址和条形码为占位，正式制卡时需替换。卡密未在效果图中展示。</p></main></body></html>`
await writeFile(new URL('card-30x15-preview.html', root), html)
const standalone = sample.replace('<meta charset="utf-8">', '<meta charset="utf-8"><title>前八位标签 · 30 × 15 mm</title>').replace('</style>', '@media screen{html,body{overflow:visible;background:#eef0ea}body{padding:40px}.label{transform:scale(4);transform-origin:top left;box-shadow:0 8px 30px #315e4b22}}</style>')
await writeFile(new URL('label-prefix-preview.html', root), standalone)
console.log(`Preview written: ${fileURLToPath(new URL('card-30x15-preview.html', root))}`)
