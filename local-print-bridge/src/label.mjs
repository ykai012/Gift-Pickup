// The overlay label is stuck onto a pre-printed card. Keep it compact at
// 30 × 15 mm and print only the brand strip and the first eight digits.
// The factory suffix and scratch-off secret must never enter this label.
export const LABEL_WIDTH_MM = 30
export const LABEL_HEIGHT_MM = 15

const escapeHtml = value => String(value).replace(/[&<>"']/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character]))

export const buildLabelHtml = (vouchers, isA4 = false) => {
  const labels = vouchers.map(voucher => {
    if (typeof voucher.card_prefix !== 'string' || !/^\d{8}$/.test(voucher.card_prefix) || Object.keys(voucher).some(key => key !== 'card_prefix')) {
      throw new Error('打印内容必须只包含八位卡号前缀。')
    }
    const prefix = escapeHtml(voucher.card_prefix.replace(/(\d{4})(?=\d)/g, '$1 '))
    return `<article class="label"><header class="brand"><div class="brand-row"><span class="brand-mark" aria-hidden="true"></span><span class="brand-name">礼遇 <span class="brand-en">LIYU</span></span><span class="brand-kind">礼品卡</span></div><div class="brand-tagline">让心意，美好抵达</div></header><div class="rule"></div><div class="caption">礼品卡编号前八位</div><div class="prefix-code">${prefix}</div><div class="caption hint">与卡面后八位合为完整卡号</div></article>`
  }).join('')
  const sheetCss = isA4
    ? '.sheet{display:flex;flex-wrap:wrap;align-content:flex-start;gap:2mm;width:210mm;height:297mm;padding:10mm}'
    : '.label{break-after:page}.label:last-child{break-after:auto}'
  return `<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><style>@page{size:${isA4 ? 'A4' : `${LABEL_WIDTH_MM}mm ${LABEL_HEIGHT_MM}mm`};margin:0}*{box-sizing:border-box}html,body{margin:0;padding:0;background:#fff;overflow:hidden}body{font-family:Arial,"Microsoft YaHei","Noto Sans SC",sans-serif;color:#222;-webkit-print-color-adjust:exact;print-color-adjust:exact}.label{width:${LABEL_WIDTH_MM}mm;height:${LABEL_HEIGHT_MM}mm;padding:.7mm 1.1mm;display:flex;flex-direction:column;justify-content:center;overflow:hidden;background:#fff;break-inside:avoid}.label>*{flex-shrink:0}.brand-row{display:flex;align-items:center;gap:.4mm;line-height:1.05;white-space:nowrap}.brand-mark{width:1.1mm;height:1.1mm;flex:none;margin-right:.15mm;background:#b48a50;transform:rotate(45deg)}.brand-name{font-size:6pt;font-weight:700;letter-spacing:.1mm;color:#315e4b}.brand-en{margin-left:.2mm;font-size:4pt;font-weight:700;letter-spacing:.18mm;color:#7d917f}.brand-kind{margin-left:auto;font-size:4pt;letter-spacing:.2mm;color:#839183}.brand-tagline{margin-top:.15mm;font-size:3.8pt;line-height:1.05;letter-spacing:.12mm;color:#8b9789}.rule{width:100%;height:.12mm;margin:.25mm 0;background:#d8c6a4}.caption{font-size:4.3pt;line-height:1.05;color:#68766b;white-space:nowrap}.prefix-code{margin-top:.45mm;font:700 12pt/1.05 "Courier New",Consolas,monospace;letter-spacing:.1mm;color:#26372d;white-space:nowrap}.hint{margin-top:.4mm;font-size:3.8pt}${sheetCss}</style></head><body><div class="sheet">${labels}</div></body></html>`
}
