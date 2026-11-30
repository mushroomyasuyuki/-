/**
 * 入稿データの PSD（Photoshop）・AI（Illustrator）を、ブラウザの中で画像（PNG/JPEG）に変える部品。
 * 注文ページ（carpet-order.js）と特許ページ（wallpaper-carpet-tool.php）の両方で使う。
 *
 * - PSD / PSB：ファイルに入っている「レイヤーを統合した絵」を読む（8・16・32bit、RGB・CMYK・グレー・インデックス・Lab・モノクロ2階調）。
 *   Photoshop で「互換性を優先」を切って保存したファイルは統合した絵がないので、読めないと伝える。
 * - AI：中に入っている PDF を pdf.js（cdnjs）で画像にする。「PDF 互換ファイルを作成」を切ったファイルは読めないと伝える。
 * 透明な部分は白にする（カーペットに透明はないため）。
 */
(function () {
  'use strict';

  const MAX_SIDE = 6000; // 作る画像の長い辺の上限（px）
  const PDFJS = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/';

  function ext(name) {
    const m = /\.([a-z0-9]+)$/i.exec(name || '');
    return m ? m[1].toLowerCase() : '';
  }

  /** PSD・AI のファイルか（拡張子で見る。中身はそれぞれ読むときに確かめる）. */
  function isDesignFile(file) {
    if (!file || !['psd', 'psb', 'ai'].includes(ext(file.name))) return false;
    // 名前が .psd でも、中身がふつうの画像（JPEG・PNG など）と分かっているものは、そのまま画像として読む
    const t = String(file.type || '');
    return !(t.indexOf('image/') === 0 && t !== 'image/vnd.adobe.photoshop' && t !== 'image/x-photoshop');
  }

  function kind(file) {
    const e = ext(file.name);
    return e === 'ai' ? 'ai' : (e === 'psd' || e === 'psb') ? 'psd' : '';
  }

  /* ------------------------------------------------------------------ PSD */

  function decodePsd(buf) {
    const dv = new DataView(buf);
    const u8 = new Uint8Array(buf);
    let p = 0;
    const u16 = () => { const v = dv.getUint16(p); p += 2; return v; };
    const u32 = () => { const v = dv.getUint32(p); p += 4; return v; };
    const len64 = () => { const hi = u32(); const lo = u32(); return hi * 4294967296 + lo; };
    if (buf.byteLength < 26 || String.fromCharCode(u8[0], u8[1], u8[2], u8[3]) !== '8BPS') {
      throw new Error('PSD ファイルとして読めませんでした（ファイルが壊れているか、PSD ではありません）。');
    }
    p = 4;
    const version = u16();
    const big = version === 2; // PSB
    p += 6;
    const channels = u16();
    const h = u32();
    const w = u32();
    const depth = u16();
    const mode = u16();
    if (!w || !h) throw new Error('PSD の大きさを読めませんでした。');
    // カラーモードのデータ（インデックスカラーの色の表）
    const cmLen = u32();
    const cmStart = p;
    p += cmLen;
    // 画像リソース：1057（バージョン情報）の「統合した絵があるか」を見る
    const resLen = u32();
    const resEnd = p + resLen;
    let merged = true;
    while (p + 12 <= resEnd) {
      if (u32() !== 0x3842494d) break; // '8BIM'
      const id = u16();
      const nameLen = u8[p];
      p += 1 + nameLen + ((nameLen + 1) % 2);
      const size = u32();
      if (id === 1057 && size >= 5) merged = u8[p + 4] !== 0;
      p += size + (size % 2);
    }
    p = resEnd;
    if (!merged) throw new Error('この PSD には統合した画像が入っていません。Photoshop の「ファイル保存オプション」で「互換性を優先」を「常に」にして保存し直すか、JPEG・PNG で書き出してお送りください。');
    // レイヤーとマスクの情報は使わないので飛ばす
    const layerLen = big ? len64() : u32(); // （p += と一緒に書くと、読み進めた分が消えるので分ける）
    p += layerLen;
    const comp = u16();
    if (comp > 1) throw new Error('この PSD は読めない圧縮形式で保存されています。JPEG・PNG で書き出してお送りください。');
    const bpr = depth === 1 ? Math.ceil(w / 8) : w * (depth / 8); // 1行のバイト数
    const nch = Math.min(channels, mode === 4 ? 4 : mode === 3 || mode === 9 ? 3 : 1);
    const plane = (c) => new Uint8Array(bpr * h);
    const planes = [];
    if (comp === 0) {
      for (let c = 0; c < nch; c++) { planes.push(u8.subarray(p, p + bpr * h)); p += bpr * h; }
    } else {
      // RLE（PackBits）：はじめに全チャンネル・全行のバイト数の表
      const counts = new Array(channels * h);
      for (let i = 0; i < channels * h; i++) counts[i] = big ? u32() : u16();
      for (let c = 0; c < channels; c++) {
        const out = c < nch ? plane(c) : null;
        for (let y = 0; y < h; y++) {
          const n = counts[c * h + y];
          if (out) {
            let i = p, o = y * bpr;
            const end = p + n, oend = o + bpr;
            while (i < end && o < oend) {
              const b = u8[i++];
              if (b < 128) { const k = b + 1; out.set(u8.subarray(i, i + k), o); i += k; o += k; }
              else if (b > 128) { const k = 257 - b; out.fill(u8[i++], o, Math.min(o + k, oend)); o += k; }
            }
          }
          p += n;
        }
        if (out) planes.push(out);
      }
    }
    if (p > buf.byteLength) throw new Error('PSD のデータが途中で切れています。');
    // 1画素の値（0〜255）を取り出す
    const val = (pl, y, x) => {
      if (depth === 8) return pl[y * bpr + x];
      if (depth === 16) return pl[y * bpr + x * 2];
      if (depth === 32) {
        const o = y * bpr + x * 4;
        const f = new DataView(pl.buffer, pl.byteOffset + o, 4).getFloat32(0);
        return Math.max(0, Math.min(255, Math.round(Math.pow(Math.max(0, f), 1 / 2.2) * 255)));
      }
      return (pl[y * bpr + (x >> 3)] >> (7 - (x & 7))) & 1 ? 0 : 255; // 1bit：1が黒
    };
    // 大きすぎる画像は縮めながら読む
    const sc = Math.min(1, MAX_SIDE / Math.max(w, h));
    const ow = Math.max(1, Math.round(w * sc)), oh = Math.max(1, Math.round(h * sc));
    const rgba = new Uint8ClampedArray(ow * oh * 4);
    const pal = mode === 2 ? u8.subarray(cmStart, cmStart + 768) : null;
    for (let yy = 0; yy < oh; yy++) {
      const y = Math.min(h - 1, Math.floor(yy / sc));
      for (let xx = 0; xx < ow; xx++) {
        const x = Math.min(w - 1, Math.floor(xx / sc));
        let r, g, b;
        if (mode === 3) { r = val(planes[0], y, x); g = val(planes[1], y, x); b = val(planes[2], y, x); }
        else if (mode === 4) {
          // PSD の CMYK は 255＝インクなし
          const c = val(planes[0], y, x), m = val(planes[1], y, x), ye = val(planes[2], y, x), k = planes[3] ? val(planes[3], y, x) : 255;
          r = (c * k) / 255; g = (m * k) / 255; b = (ye * k) / 255;
        } else if (mode === 2 && pal) { const i = planes[0][y * bpr + x]; r = pal[i]; g = pal[256 + i]; b = pal[512 + i]; }
        else if (mode === 9) {
          const L = (val(planes[0], y, x) * 100) / 255, A = val(planes[1], y, x) - 128, B = val(planes[2], y, x) - 128;
          [r, g, b] = lab2rgb(L, A, B);
        } else { r = g = b = val(planes[0], y, x); }
        const o = (yy * ow + xx) * 4;
        rgba[o] = r; rgba[o + 1] = g; rgba[o + 2] = b; rgba[o + 3] = 255;
      }
    }
    return { width: ow, height: oh, srcWidth: w, srcHeight: h, data: rgba };
  }

  function lab2rgb(L, A, B) {
    let y = (L + 16) / 116, x = A / 500 + y, z = y - B / 200;
    const f = (t) => (t * t * t > 0.008856 ? t * t * t : (t - 16 / 116) / 7.787);
    x = 0.95047 * f(x); y = f(y); z = 1.08883 * f(z);
    let r = x * 3.2406 + y * -1.5372 + z * -0.4986, g = x * -0.9689 + y * 1.8758 + z * 0.0415, b = x * 0.0557 + y * -0.204 + z * 1.057;
    const gm = (c) => (c > 0.0031308 ? 1.055 * Math.pow(c, 1 / 2.4) - 0.055 : 12.92 * c);
    return [gm(r), gm(g), gm(b)].map((c) => Math.max(0, Math.min(255, Math.round(c * 255))));
  }

  /* ------------------------------------------------------------------- AI */

  let pdfjsReady = null;
  function loadPdfjs() {
    if (window.pdfjsLib) return Promise.resolve(window.pdfjsLib);
    if (!pdfjsReady) {
      pdfjsReady = new Promise((res, rej) => {
        const s = document.createElement('script');
        s.src = PDFJS + 'pdf.min.js';
        s.onload = () => {
          if (!window.pdfjsLib) { rej(new Error('AI を読む部品を読み込めませんでした。')); return; }
          window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS + 'pdf.worker.min.js';
          res(window.pdfjsLib);
        };
        s.onerror = () => { pdfjsReady = null; rej(new Error('AI を読む部品を読み込めませんでした。通信の状態を確かめて、もう一度お試しください。')); };
        document.head.appendChild(s);
      });
    }
    return pdfjsReady;
  }

  async function renderAi(buf) {
    const head = new TextDecoder('latin1').decode(new Uint8Array(buf, 0, Math.min(1024, buf.byteLength)));
    if (head.indexOf('%PDF') === -1) {
      throw new Error('この AI ファイルは読めませんでした。Illustrator で「PDF 互換ファイルを作成」にチェックを入れて保存し直すか、JPEG・PNG で書き出してお送りください。');
    }
    const lib = await loadPdfjs();
    let doc;
    try {
      doc = await lib.getDocument({ data: new Uint8Array(buf) }).promise;
    } catch (e) {
      throw new Error('AI ファイルを読めませんでした（' + (e && e.message ? e.message : 'ファイルが壊れている可能性があります') + '）。JPEG・PNG で書き出してお送りください。');
    }
    const page = await doc.getPage(1);
    const vp1 = page.getViewport({ scale: 1 });
    const scale = Math.min(MAX_SIDE / Math.max(vp1.width, vp1.height), 16);
    const vp = page.getViewport({ scale });
    const cv = document.createElement('canvas');
    cv.width = Math.max(1, Math.round(vp.width));
    cv.height = Math.max(1, Math.round(vp.height));
    const ctx = cv.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, cv.width, cv.height);
    await page.render({ canvasContext: ctx, viewport: vp, background: 'rgb(255,255,255)' }).promise;
    doc.destroy();
    return cv;
  }

  /* --------------------------------------------------------------- 共通 */

  function toBlob(cv) {
    return new Promise((res) => cv.toBlob((b) => {
      // PNG が大きすぎるときは JPEG（高画質）にする
      if (b && b.size <= 25 * 1024 * 1024) { res({ blob: b, type: 'png' }); return; }
      cv.toBlob((j) => res({ blob: j, type: 'jpg' }), 'image/jpeg', 0.95);
    }, 'image/png'));
  }

  /**
   * PSD・AI を画像に変える。戻り値：{ file（PNG/JPEG の File）, width, height, kind（'psd'|'ai'）, note }
   */
  async function toImage(file) {
    const k = kind(file);
    if (!k) throw new Error('PSD・AI のファイルではありません。');
    const buf = await file.arrayBuffer();
    let cv, note = '';
    if (k === 'psd') {
      const r = decodePsd(buf);
      cv = document.createElement('canvas');
      cv.width = r.width; cv.height = r.height;
      cv.getContext('2d').putImageData(new ImageData(r.data, r.width, r.height), 0, 0);
      if (r.width !== r.srcWidth) note = '（元の大きさ ' + r.srcWidth + '×' + r.srcHeight + 'px を、確認用に ' + r.width + '×' + r.height + 'px にしています）';
    } else {
      cv = await renderAi(buf);
    }
    const out = await toBlob(cv);
    if (!out.blob) throw new Error('画像を作れませんでした（画像が大きすぎる可能性があります）。');
    const base = (file.name || 'design').replace(/\.[^.]+$/, '');
    const img = new File([out.blob], base + '.' + out.type, { type: out.type === 'png' ? 'image/png' : 'image/jpeg' });
    return { file: img, width: cv.width, height: cv.height, kind: k, note };
  }

  window.CFPDesignFile = { isDesignFile, toImage, decodePsd };
})();
