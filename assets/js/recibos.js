/**
 * Recibos y comprobantes de pago CLINOVA (PDF media carta horizontal con jsPDF).
 *
 *   Recibos.abrir(idRecibo)                          → ventana con vista previa, descargar, imprimir, WhatsApp
 *   Recibos.listar({ tipo: 'cliente', id_pedido })   → pagos de una venta (con saldo)
 *   Recibos.listar({ tipo: 'proveedor', ref })       → comprobantes de pago de una compra
 *   Recibos.listar({ tipo: 'caja', id_movimiento })  → vale / recibo de un movimiento de caja
 *
 * Se usa desde php/<modulo>/index.php. Carga jsPDF por su cuenta si la página no lo tiene.
 */
(function () {
    'use strict';

    const SCRIPT_SRC = (document.currentScript && document.currentScript.src) || window.location.href;
    const API = new URL('../../php/recibos/', SCRIPT_SRC).href;
    const VERSION = (function () {
        try { return new URL(SCRIPT_SRC).searchParams.get('v') || ''; } catch (e) { return ''; }
    })();

    const AZUL = [31, 168, 255], AZUL_OSCURO = [2, 119, 189], TEXTO = [30, 41, 59], TEXTO_CLARO = [100, 116, 139];
    const LINEA = [226, 232, 240], FONDO = [247, 250, 252], BLANCO = [255, 255, 255], VERDE = [22, 163, 74], ROJO = [197, 48, 48];

    const TITULOS = {
        Cliente: 'RECIBO DE PAGO',
        Proveedor: 'COMPROBANTE DE PAGO',
        CajaEgreso: 'VALE DE CAJA CHICA',
        CajaIngreso: 'RECIBO DE INGRESO A CAJA'
    };

    const q = n => 'Q' + (Number(n) || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const fecha = f => {
        if (!f) return '';
        const m = String(f).match(/^(\d{4})-(\d{2})-(\d{2})/);
        return m ? `${m[3]}/${m[2]}/${m[1]}` : String(f);
    };
    const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const clave = r => r.tipo === 'Caja' ? (r.es_ingreso || r.observaciones === 'Ingreso' ? 'CajaIngreso' : 'CajaEgreso') : r.tipo;

    function toast(msg, type) {
        if (typeof window.uiToast === 'function') window.uiToast(msg, type || 'info', 4500);
        else alert(msg);
    }

    // ---------- jsPDF bajo demanda ----------
    let jspdfPromise = null;
    function cargarJsPDF() {
        if (window.jspdf && window.jspdf.jsPDF) return Promise.resolve();
        if (!jspdfPromise) {
            jspdfPromise = new Promise((resolve, reject) => {
                const s = document.createElement('script');
                s.src = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';
                s.onload = resolve;
                s.onerror = () => { jspdfPromise = null; reject(new Error('No se pudo cargar el generador de PDF')); };
                document.head.appendChild(s);
            });
        }
        return jspdfPromise;
    }

    // ---------- Logo (mismo tratamiento que el PDF de cotizaciones) ----------
    let logoPromise = null;
    function cargarLogo() {
        if (logoPromise) return logoPromise;
        logoPromise = (async () => {
            try {
                const url = new URL('../img/CLINOVA.png', SCRIPT_SRC);
                if (VERSION) url.searchParams.set('v', VERSION);
                const blob = await fetch(url.href).then(r => { if (!r.ok) throw 0; return r.blob(); });
                const src = await new Promise((ok, ko) => { const fr = new FileReader(); fr.onload = () => ok(fr.result); fr.onerror = ko; fr.readAsDataURL(blob); });
                const img = new Image();
                await new Promise((ok, ko) => { img.onload = ok; img.onerror = ko; img.src = src; });
                const scale = Math.min(1, 650 / img.naturalWidth);
                const c = document.createElement('canvas');
                c.width = Math.round(img.naturalWidth * scale);
                c.height = Math.round(img.naturalHeight * scale);
                const ctx = c.getContext('2d');
                ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
                ctx.drawImage(img, 0, 0, c.width, c.height);
                return { dataUrl: c.toDataURL('image/jpeg', 0.9), w: c.width, h: c.height };
            } catch (e) { return null; }
        })();
        return logoPromise;
    }

    // ---------- PDF ----------
    async function generarPDF(r) {
        await cargarJsPDF();
        const { jsPDF } = window.jspdf;
        const doc = new jsPDF({ unit: 'mm', orientation: 'landscape', format: [215.9, 139.7] });
        const PW = 215.9, PH = 139.7, ML = 10, MR = PW - 10, W = MR - ML;
        const k = clave(r);
        const titulo = TITULOS[k] || 'RECIBO';
        const logo = await cargarLogo();
        const color = c => doc.setTextColor(c[0], c[1], c[2]);

        doc.setProperties({ title: titulo + ' ' + r.numero_recibo, author: 'CLINOVA', creator: 'CLINOVA' });

        // Encabezado
        doc.setFillColor(...AZUL_OSCURO); doc.rect(0, 0, PW, 4, 'F');
        doc.setFillColor(...AZUL); doc.rect(0, 4, PW, 0.8, 'F');
        let hb = 31;
        if (logo) {
            const lw = 30, lh = Math.min(20, lw * (logo.h / logo.w));
            doc.addImage(logo.dataUrl, 'JPEG', ML, 6.5, lw, lh);
            hb = Math.max(hb, 6.5 + lh + 2);
        } else {
            doc.setFont('helvetica', 'bold'); doc.setFontSize(20); color(AZUL_OSCURO); doc.text('CLINOVA', ML, 20);
        }
        doc.setFont('helvetica', 'bold'); doc.setFontSize(12.5); color(AZUL_OSCURO);
        doc.text(titulo, MR, 12.8, { align: 'right' });
        doc.setFontSize(9); color(TEXTO);
        doc.text('No. ' + r.numero_recibo, MR, 18.4, { align: 'right' });
        doc.setFont('helvetica', 'normal'); doc.setFontSize(7); color(TEXTO_CLARO);
        doc.text('Fecha: ' + fecha(r.fecha_pago), MR, 22.3, { align: 'right' });
        const tels = [r.suc_telefono, r.suc_telefono2].filter(Boolean).join(' • ');
        if (tels) {
            const t = 'Tel: ' + tels;
            doc.setFont('helvetica', 'bold'); doc.setFontSize(6.6);
            const pw = doc.getTextWidth(t) + 7;
            doc.setFillColor(...AZUL_OSCURO); doc.roundedRect(MR - pw, 24.4, pw, 4.7, 2.3, 2.3, 'F');
            color(BLANCO); doc.text(t, MR - pw / 2, 27.55, { align: 'center' });
        }
        if ((r.direccion_pdf || '').trim()) {
            doc.setFont('helvetica', 'normal'); doc.setFontSize(6.4); color(TEXTO_CLARO);
            doc.text(doc.splitTextToSize(r.direccion_pdf.trim(), 150)[0], MR, 31.4, { align: 'right' });
            hb = Math.max(hb, 33);
        }
        doc.setDrawColor(...LINEA); doc.setLineWidth(0.3); doc.line(ML, hb, MR, hb);

        // Caja del monto (derecha)
        let y = hb + 5;
        const boxW = 58, boxH = 17, boxX = MR - boxW;
        doc.setFillColor(...FONDO); doc.setDrawColor(...AZUL); doc.setLineWidth(0.5);
        doc.roundedRect(boxX, y, boxW, boxH, 2.5, 2.5, 'FD');
        doc.setFont('helvetica', 'bold'); doc.setFontSize(6.5); color(TEXTO_CLARO);
        doc.text(k === 'CajaEgreso' || k === 'Proveedor' ? 'MONTO ENTREGADO' : 'MONTO RECIBIDO', boxX + boxW / 2, y + 5, { align: 'center' });
        doc.setFontSize(16); color(AZUL_OSCURO);
        doc.text(q(r.monto), boxX + boxW / 2, y + 12.6, { align: 'center' });

        // Renglones
        const etiquetas = {
            Cliente: ['Recibimos de:', 'La cantidad de:', 'Por concepto de:'],
            Proveedor: ['Pagado a:', 'La cantidad de:', 'Por concepto de:'],
            CajaEgreso: ['Entregado a:', 'La cantidad de:', 'Por concepto de:'],
            CajaIngreso: ['Recibido de:', 'La cantidad de:', 'Por concepto de:']
        }[k];
        const anchoTxt = boxX - ML - 6;
        const concepto = k.indexOf('Caja') === 0
            ? [r.documento, r.concepto].filter(Boolean).join(' — ')
            : [r.concepto, r.documento].filter(Boolean).join(' — ');
        const persona = (r.persona || '').trim() || (k.indexOf('Caja') === 0 ? '______________________________' : '');
        const filas = [
            [etiquetas[0], persona],
            [etiquetas[1], r.monto_letras || ''],
            [etiquetas[2], concepto],
            ['Forma de pago:', [r.forma_pago, r.referencia_pago ? 'Ref. ' + r.referencia_pago : ''].filter(Boolean).join(' · ')]
        ];
        y += 4;
        filas.forEach(([lab, val]) => {
            doc.setFont('helvetica', 'bold'); doc.setFontSize(7.4); color(TEXTO_CLARO);
            doc.text(lab, ML, y);
            doc.setFont('helvetica', 'normal'); doc.setFontSize(8.6); color(TEXTO);
            const lines = doc.splitTextToSize(String(val || ''), anchoTxt - 30).slice(0, 2);
            doc.text(lines, ML + 30, y);
            const yl = y + 1.4 + (lines.length - 1) * 3.8;
            doc.setDrawColor(...LINEA); doc.setLineWidth(0.25); doc.line(ML + 30, yl, ML + anchoTxt, yl);
            y = yl + 5.6;
        });
        y = Math.max(y, hb + 5 + boxH + 4);

        // Resumen de saldos (ventas y compras)
        if ((k === 'Cliente' || k === 'Proveedor') && r.total_documento !== null && r.total_documento !== undefined) {
            const celdas = [
                ['Total del documento', q(r.total_documento), TEXTO],
                ['Saldo anterior', q(r.saldo_anterior), TEXTO],
                ['Este pago', q(r.monto), AZUL_OSCURO],
                ['Saldo pendiente', q(r.saldo_posterior), Number(r.saldo_posterior) > 0.009 ? ROJO : VERDE]
            ];
            const cw = W / 4;
            doc.setFillColor(...FONDO); doc.setDrawColor(...LINEA); doc.setLineWidth(0.3);
            doc.roundedRect(ML, y, W, 12.5, 2, 2, 'FD');
            celdas.forEach(([lab, val, c], i) => {
                const cx = ML + cw * i + cw / 2;
                if (i) doc.line(ML + cw * i, y + 2.5, ML + cw * i, y + 10);
                doc.setFont('helvetica', 'normal'); doc.setFontSize(6.2); color(TEXTO_CLARO);
                doc.text(lab.toUpperCase(), cx, y + 4.6, { align: 'center' });
                doc.setFont('helvetica', 'bold'); doc.setFontSize(9.5); color(c);
                doc.text(val, cx, y + 9.6, { align: 'center' });
            });
            y += 16;
        }

        if (r.observaciones && k !== 'CajaEgreso' && k !== 'CajaIngreso') {
            doc.setFont('helvetica', 'italic'); doc.setFontSize(6.8); color(TEXTO_CLARO);
            doc.text(doc.splitTextToSize('Obs.: ' + r.observaciones, W).slice(0, 2), ML, y);
        }

        // Firmas
        const firmas = {
            Cliente: [['Recibido por (CLINOVA)', r.usuario_nombre], ['Cliente', r.persona]],
            Proveedor: [['Entregado por (CLINOVA)', r.usuario_nombre], ['Recibido por (proveedor)', '']],
            CajaEgreso: [['Autorizado por', r.usuario_nombre], ['Recibido por', (r.persona || '').trim()]],
            CajaIngreso: [['Recibido por (CLINOVA)', r.usuario_nombre], ['Entregado por', (r.persona || '').trim()]]
        }[k];
        const fy = 117.5, fw = 70;
        firmas.forEach(([lab, nom], i) => {
            const x = i === 0 ? ML + 8 : MR - 8 - fw;
            doc.setDrawColor(...TEXTO_CLARO); doc.setLineWidth(0.3); doc.line(x, fy, x + fw, fy);
            doc.setFont('helvetica', 'bold'); doc.setFontSize(7); color(TEXTO);
            doc.text(nom ? String(nom) : ' ', x + fw / 2, fy + 3.6, { align: 'center' });
            doc.setFont('helvetica', 'normal'); doc.setFontSize(6.3); color(TEXTO_CLARO);
            doc.text(lab, x + fw / 2, fy + 7, { align: 'center' });
        });

        // Pie
        doc.setDrawColor(...LINEA); doc.line(ML, 129.5, MR, 129.5);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(5.8); color(TEXTO_CLARO);
        doc.text('Documento interno de control de pagos · No es factura', ML, 133.5);
        doc.text((r.sucursal_nombre || 'CLINOVA'), MR, 133.5, { align: 'right' });
        doc.text(k === 'Cliente' ? 'Gracias por su pago' : 'CLINOVA', PW / 2, 137, { align: 'center' });

        // Sello "PAGADO": el pago que deja la venta (o la compra) sin saldo
        if (!r.anulado && (k === 'Cliente' || k === 'Proveedor') && r.saldo_posterior !== null && r.saldo_posterior !== undefined
            && Number(r.saldo_posterior) <= 0.009) {
            const sx = MR - 34, sy = 92;
            doc.setDrawColor(...VERDE); doc.setLineWidth(0.9);
            doc.roundedRect(sx - 2, sy - 7.5, 38, 13, 2, 2, 'S');
            doc.setLineWidth(0.3); doc.roundedRect(sx - 0.8, sy - 6.3, 35.6, 10.6, 1.5, 1.5, 'S');
            doc.setFont('helvetica', 'bold'); doc.setFontSize(15); color(VERDE);
            doc.text('PAGADO', sx + 17, sy + 0.4, { align: 'center' });
            doc.setFontSize(5.6);
            doc.text(k === 'Cliente' ? 'CUENTA CANCELADA' : 'COMPRA CANCELADA', sx + 17, sy + 3.6, { align: 'center' });
        }

        if (r.anulado) {
            doc.saveGraphicsState && doc.saveGraphicsState();
            try { doc.setGState(new doc.GState({ opacity: 0.18 })); } catch (e) { /* jsPDF sin GState */ }
            doc.setFont('helvetica', 'bold'); doc.setFontSize(64); color(ROJO);
            doc.text('ANULADO', PW / 2, PH / 2 + 10, { align: 'center', angle: 18 });
            doc.restoreGraphicsState && doc.restoreGraphicsState();
        }
        return doc;
    }

    // ---------- Ventana (estilos propios para funcionar en cualquier pantalla) ----------
    function asegurarEstilos() {
        if (document.getElementById('recibosStyles')) return;
        const st = document.createElement('style');
        st.id = 'recibosStyles';
        st.textContent = `
        .rcb-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:100050;display:flex;align-items:center;justify-content:center;padding:16px;}
        .rcb-modal{background:#fff;border-radius:16px;width:min(900px,100%);max-height:94vh;display:flex;flex-direction:column;box-shadow:0 25px 60px rgba(0,0,0,.3);overflow:hidden;font-family:inherit;}
        .rcb-modal.rcb-small{width:min(620px,100%);}
        .rcb-head{display:flex;align-items:center;justify-content:space-between;gap:1rem;padding:1rem 1.25rem;border-bottom:1px solid #E2E8F0;}
        .rcb-head h3{margin:0;font-size:1.05rem;color:#1E293B;display:flex;align-items:center;gap:.5rem;}
        .rcb-head small{display:block;color:#64748B;font-weight:400;font-size:.8rem;margin-top:2px;}
        .rcb-x{border:none;background:#F1F5F9;width:34px;height:34px;border-radius:10px;cursor:pointer;font-size:1rem;color:#475569;}
        .rcb-body{padding:1rem 1.25rem;overflow:auto;}
        .rcb-frame{width:100%;height:62vh;border:1px solid #E2E8F0;border-radius:10px;background:#F8FAFC;}
        .rcb-actions{display:flex;gap:.5rem;flex-wrap:wrap;justify-content:flex-end;padding:1rem 1.25rem;border-top:1px solid #E2E8F0;}
        .rcb-btn{display:inline-flex;align-items:center;gap:.4rem;padding:.6rem 1rem;border-radius:10px;border:2px solid #E2E8F0;background:#fff;font-weight:600;font-size:.88rem;cursor:pointer;color:#1E293B;font-family:inherit;}
        .rcb-btn:hover{border-color:#1FA8FF;color:#0277BD;}
        .rcb-btn.rcb-primary{background:linear-gradient(135deg,#1FA8FF,#0277BD);border-color:transparent;color:#fff;}
        .rcb-btn.rcb-wa{background:#25D366;border-color:#25D366;color:#fff;}
        .rcb-sum{display:grid;grid-template-columns:repeat(3,1fr);gap:.5rem;margin-bottom:1rem;}
        .rcb-sum div{background:#F8FAFC;border:1px solid #E2E8F0;border-radius:10px;padding:.6rem .8rem;}
        .rcb-sum span{display:block;font-size:.7rem;text-transform:uppercase;letter-spacing:.03em;color:#64748B;}
        .rcb-sum strong{font-size:1.05rem;color:#1E293B;}
        .rcb-list{width:100%;border-collapse:collapse;font-size:.88rem;}
        .rcb-list th{text-align:left;font-size:.72rem;text-transform:uppercase;color:#64748B;padding:.5rem;border-bottom:2px solid #E2E8F0;}
        .rcb-list td{padding:.6rem .5rem;border-bottom:1px solid #F1F5F9;color:#1E293B;}
        .rcb-list td.num{font-weight:700;color:#0277BD;white-space:nowrap;}
        .rcb-empty{text-align:center;color:#64748B;padding:1.5rem;}
        @media (max-width:600px){.rcb-sum{grid-template-columns:1fr;}.rcb-frame{height:50vh;}}
        `;
        document.head.appendChild(st);
    }

    function abrirVentana(html, pequeña) {
        asegurarEstilos();
        const bd = document.createElement('div');
        bd.className = 'rcb-backdrop';
        bd.innerHTML = `<div class="rcb-modal${pequeña ? ' rcb-small' : ''}" role="dialog" aria-modal="true">${html}</div>`;
        document.body.appendChild(bd);
        const cerrar = () => {
            bd.remove();
            document.removeEventListener('keydown', onKey);
            if (bd._onClose) bd._onClose();
        };
        const onKey = e => { if (e.key === 'Escape') cerrar(); };
        document.addEventListener('keydown', onKey);
        bd.addEventListener('click', e => { if (e.target === bd) cerrar(); });
        bd.querySelectorAll('[data-rcb-close]').forEach(b => b.addEventListener('click', cerrar));
        bd._cerrar = cerrar;
        return bd;
    }

    async function api(path) {
        const res = await fetch(API + path, { credentials: 'same-origin' });
        const data = await res.json();
        if (!data.success) throw new Error(data.message || 'Error al consultar el recibo');
        return data;
    }

    function nombreArchivo(r) {
        return (TITULOS[clave(r)] || 'Recibo').replace(/\s+/g, '_') + '_' + r.numero_recibo + '.pdf';
    }

    function mensajeWhatsApp(r) {
        const k = clave(r);
        if (k === 'Cliente') {
            let m = `Hola ${r.persona}, le compartimos su recibo de pago ${r.numero_recibo} por ${q(r.monto)} (${r.documento}).`;
            m += Number(r.saldo_posterior) > 0.009 ? ` Saldo pendiente: ${q(r.saldo_posterior)}.` : ' Su cuenta queda cancelada. ¡Gracias por su pago!';
            return m + ' Adjunto el PDF.';
        }
        if (k === 'Proveedor') return `Buen día, le compartimos el comprobante de pago ${r.numero_recibo} por ${q(r.monto)} (${r.documento}). Adjunto el PDF.`;
        return `${TITULOS[k]} ${r.numero_recibo} por ${q(r.monto)}.`;
    }

    /** Ventana de un recibo: vista previa + descargar / imprimir / WhatsApp */
    async function abrir(idRecibo, opts) {
        opts = opts || {};
        let r, doc;
        try {
            r = (await api('ver.php?id=' + encodeURIComponent(idRecibo))).recibo;
            doc = await generarPDF(r);
        } catch (e) {
            toast(e.message || 'No se pudo generar el recibo', 'error');
            return;
        }
        const blob = doc.output('blob');
        const url = URL.createObjectURL(blob);
        const k = clave(r);
        const tel = String(r.persona_telefono || '').replace(/\D/g, '');
        const bd = abrirVentana(`
            <div class="rcb-head">
                <h3><i class="bi bi-receipt"></i><span>${esc(TITULOS[k])} ${esc(r.numero_recibo)}<small>${esc(r.persona || '')} · ${q(r.monto)} · ${fecha(r.fecha_pago)}${r.anulado ? ' · <b style="color:#C53030">ANULADO</b>' : ''}</small></span></h3>
                <button class="rcb-x" data-rcb-close title="Cerrar"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="rcb-body"><iframe class="rcb-frame" src="${url}#toolbar=0&view=FitH" title="Vista previa del recibo"></iframe></div>
            <div class="rcb-actions">
                <button class="rcb-btn" data-rcb-close>Cerrar</button>
                ${k === 'Cliente' || k === 'Proveedor' ? `<button class="rcb-btn rcb-wa" data-act="wa"><i class="bi bi-whatsapp"></i> WhatsApp</button>` : ''}
                <button class="rcb-btn" data-act="dl"><i class="bi bi-download"></i> Descargar PDF</button>
                <button class="rcb-btn rcb-primary" data-act="print"><i class="bi bi-printer"></i> Imprimir</button>
            </div>`);
        bd._onClose = () => { setTimeout(() => URL.revokeObjectURL(url), 1000); if (opts.onClose) opts.onClose(); };
        bd.querySelector('[data-act=dl]').addEventListener('click', () => doc.save(nombreArchivo(r)));
        bd.querySelector('[data-act=print]').addEventListener('click', () => {
            const ifr = bd.querySelector('iframe');
            try { ifr.contentWindow.focus(); ifr.contentWindow.print(); }
            catch (e) { window.open(url, '_blank'); }
        });
        const wa = bd.querySelector('[data-act=wa]');
        if (wa) wa.addEventListener('click', async () => {
            const file = new File([blob], nombreArchivo(r), { type: 'application/pdf' });
            // En celular se comparte el PDF directo; en computadora se descarga y se abre WhatsApp con el mensaje
            if (navigator.canShare && navigator.canShare({ files: [file] })) {
                try { await navigator.share({ files: [file], text: mensajeWhatsApp(r) }); return; } catch (e) { /* cancelado */ }
            }
            doc.save(nombreArchivo(r));
            let t = tel;
            if (t.length === 8) t = '502' + t;
            window.open(t ? `https://wa.me/${t}?text=${encodeURIComponent(mensajeWhatsApp(r))}`
                          : `https://wa.me/?text=${encodeURIComponent(mensajeWhatsApp(r))}`, '_blank');
            if (!t) toast('No hay teléfono registrado: elige el contacto en WhatsApp y adjunta el PDF descargado', 'info');
        });
    }

    /** Lista de pagos de un documento. Con un solo recibo y opts.directo, lo abre de una vez. */
    async function listar(params, opts) {
        opts = opts || {};
        let data;
        try {
            data = await api('listar.php?' + new URLSearchParams(params).toString());
        } catch (e) {
            toast(e.message, 'error');
            return;
        }
        const recibos = data.recibos || [];
        if (opts.directo && recibos.length === 1) return abrir(recibos[0].id_recibo, opts);

        const esCliente = params.tipo === 'cliente';
        const titulo = esCliente ? 'Recibos de pago' : params.tipo === 'proveedor' ? 'Comprobantes de pago' : 'Recibos';
        const resumen = esCliente ? `
            <div class="rcb-sum">
                <div><span>Total de la venta</span><strong>${q(data.total)}</strong></div>
                <div><span>Pagado</span><strong style="color:#16A34A">${q(data.pagado)}</strong></div>
                <div><span>Saldo pendiente</span><strong style="color:${data.saldo > 0.009 ? '#C53030' : '#16A34A'}">${q(data.saldo)}</strong></div>
            </div>` : '';
        const filas = recibos.length ? recibos.map(r => `
            <tr>
                <td class="num">${esc(r.numero_recibo)}</td>
                <td>${fecha(r.fecha_pago)}</td>
                <td>${esc(r.concepto)}</td>
                <td>${esc(r.forma_pago)}${r.referencia_pago ? ' · ' + esc(r.referencia_pago) : ''}</td>
                <td style="text-align:right;font-weight:700">${q(r.monto)}</td>
                <td style="text-align:right"><button class="rcb-btn" data-id="${r.id_recibo}" style="padding:.35rem .7rem"><i class="bi bi-eye"></i> Ver</button></td>
            </tr>`).join('') : `<tr><td colspan="6" class="rcb-empty">${esCliente ? 'Esta venta aún no tiene pagos registrados' : 'Esta compra aún no tiene pagos registrados'}</td></tr>`;
        const bd = abrirVentana(`
            <div class="rcb-head">
                <h3><i class="bi bi-receipt-cutoff"></i><span>${titulo}<small>${esc(data.documento || '')}${data.persona ? ' · ' + esc(data.persona) : ''}</small></span></h3>
                <button class="rcb-x" data-rcb-close title="Cerrar"><i class="bi bi-x-lg"></i></button>
            </div>
            <div class="rcb-body">
                ${resumen}
                <table class="rcb-list">
                    <thead><tr><th>No.</th><th>Fecha</th><th>Concepto</th><th>Forma de pago</th><th style="text-align:right">Monto</th><th></th></tr></thead>
                    <tbody>${filas}</tbody>
                </table>
            </div>
            <div class="rcb-actions">
                ${opts.onPagar && esCliente && data.saldo > 0.009 ? `<button class="rcb-btn rcb-primary" data-act="pagar"><i class="bi bi-cash-coin"></i> Registrar pago</button>` : ''}
                <button class="rcb-btn" data-rcb-close>Cerrar</button>
            </div>`, true);
        bd.querySelectorAll('button[data-id]').forEach(b => b.addEventListener('click', () => abrir(b.dataset.id)));
        const pagar = bd.querySelector('[data-act=pagar]');
        if (pagar) pagar.addEventListener('click', () => { bd._cerrar(); opts.onPagar(data); });
    }

    window.Recibos = { abrir, listar, generarPDF };
})();
