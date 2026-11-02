// LF-100460 — a imagem de uma publicação para redes sociais.
//
// UMA função desenha (drawSocialPost): a pré-visualização no ecrã e o PNG que
// o consultor descarrega são o mesmo <canvas>, no tamanho exato da rede
// (RealEstateSocialPost::FORMATS). Dois desenhos seriam duas verdades — a
// lição dos flyers (FlyerPreview).
//
// Composição: a fotografia a cobrir a imagem toda, uma faixa escura em baixo
// para o texto se ler, e por cima a etiqueta (sobre o dourado), o título, o
// preço, a localização e a chamada à ação. Sem fotografia, fundo da marca.

export const BRAND = { dark: "#212121", gold: "#EAB849", goldInk: "#212121", white: "#FFFFFF" };
export const FONT = "BwModelica, ui-sans-serif, system-ui, sans-serif";

/** As medidas, todas relativas ao lado mais curto: a mesma composição em qualquer formato. */
export function layout(width, height) {
    const unit = Math.min(width, height);
    const pad = Math.round(unit * 0.065);
    return {
        width,
        height,
        pad,
        textWidth: width - pad * 2,
        kicker: Math.round(unit * 0.034),
        headline: Math.round(unit * 0.062),
        price: Math.round(unit * 0.07),
        location: Math.round(unit * 0.036),
        cta: Math.round(unit * 0.032),
        brand: Math.round(unit * 0.03),
        // A faixa escura: a metade de baixo, mais alta nos formatos baixos.
        shadeFrom: Math.round(height * (width > height ? 0.25 : 0.45)),
    };
}

/**
 * Parte um texto em linhas que cabem em maxWidth (medido pelo próprio canvas).
 * Uma palavra maior do que a linha fica sozinha na linha (é cortada pelo
 * limite de linhas, nunca a meio). Devolve no máximo maxLines; a última leva
 * «…» quando sobra texto.
 */
export function wrapLines(text, maxWidth, measure, maxLines = 3) {
    const words = String(text || "").replace(/\s+/g, " ").trim().split(" ").filter(Boolean);
    const lines = [];
    let line = "";
    let i = 0;
    for (; i < words.length; i++) {
        const next = line ? `${line} ${words[i]}` : words[i];
        if (line && measure(next) > maxWidth) {
            lines.push(line);
            line = words[i];
            if (lines.length === maxLines) break;
        } else {
            line = next;
        }
    }
    if (lines.length < maxLines && line) {
        lines.push(line);
        line = "";
        i = words.length;
    }
    if (i < words.length && lines.length) {
        let last = lines[lines.length - 1];
        while (last && measure(`${last}…`) > maxWidth) last = last.split(" ").slice(0, -1).join(" ");
        lines[lines.length - 1] = `${last || lines[lines.length - 1]}…`;
    }
    return lines;
}

/** Como a fotografia cobre a imagem toda sem se deformar (object-fit: cover). */
export function coverRect(imgWidth, imgHeight, width, height) {
    if (!imgWidth || !imgHeight) return { sx: 0, sy: 0, sw: imgWidth || 0, sh: imgHeight || 0 };
    const scale = Math.max(width / imgWidth, height / imgHeight);
    const sw = width / scale;
    const sh = height / scale;
    return { sx: (imgWidth - sw) / 2, sy: (imgHeight - sh) / 2, sw, sh };
}

/**
 * Desenha a publicação no contexto 2D dado. `image` é a fotografia já
 * carregada (ou null). Devolve as linhas de texto desenhadas, por bloco —
 * é o que os testes leem.
 */
export function drawSocialPost(ctx, post, image = null) {
    const width = post?.width || 1080;
    const height = post?.height || 1080;
    const f = post?.fields || {};
    const L = layout(width, height);
    const drawn = {};

    ctx.clearRect(0, 0, width, height);
    if (image && (image.naturalWidth || image.width)) {
        const iw = image.naturalWidth || image.width;
        const ih = image.naturalHeight || image.height;
        const { sx, sy, sw, sh } = coverRect(iw, ih, width, height);
        ctx.drawImage(image, sx, sy, sw, sh, 0, 0, width, height);
        drawn.photo = true;
    } else {
        ctx.fillStyle = BRAND.dark;
        ctx.fillRect(0, 0, width, height);
        drawn.photo = false;
    }

    // A faixa escura de baixo, para o texto branco se ler sobre qualquer fotografia.
    const shade = ctx.createLinearGradient(0, L.shadeFrom, 0, height);
    shade.addColorStop(0, "rgba(33,33,33,0)");
    shade.addColorStop(0.45, "rgba(33,33,33,0.7)");
    shade.addColorStop(1, "rgba(33,33,33,0.92)");
    ctx.fillStyle = shade;
    ctx.fillRect(0, L.shadeFrom, width, height - L.shadeFrom);

    // A marca, em cima à esquerda.
    ctx.textBaseline = "top";
    ctx.font = `700 ${L.brand}px ${FONT}`;
    ctx.fillStyle = BRAND.white;
    ctx.fillText("L&F Imovida", L.pad, L.pad);

    // O texto, de baixo para cima: o fim fica sempre a pad da borda.
    const blocks = [];
    const measureAt = (font) => {
        ctx.font = font;
        return (t) => ctx.measureText(t).width;
    };
    const add = (key, text, size, weight, maxLines, color = BRAND.white) => {
        if (!String(text || "").trim()) return;
        const font = `${weight} ${size}px ${FONT}`;
        const lines = wrapLines(text, L.textWidth, measureAt(font), maxLines);
        blocks.push({ key, font, size, lines, color });
    };
    add("headline", f.headline, L.headline, 800, 3);
    add("price", f.price_label, L.price, 800, 1, BRAND.gold);
    add("location", f.location_label, L.location, 500, 2);
    add("cta", f.cta, L.cta, 600, 2);

    const gap = Math.round(L.headline * 0.35);
    const lineHeight = (size) => Math.round(size * 1.18);
    let y = height - L.pad - blocks.reduce((h, b) => h + b.lines.length * lineHeight(b.size), 0) - gap * Math.max(0, blocks.length - 1);

    // A etiqueta (Vende-se / Arrenda-se), sobre o dourado, por cima do título.
    if (String(f.kicker || "").trim()) {
        const font = `800 ${L.kicker}px ${FONT}`;
        ctx.font = font;
        const text = wrapLines(f.kicker, L.textWidth, (t) => ctx.measureText(t).width, 1)[0] || "";
        const padX = Math.round(L.kicker * 0.6);
        const boxH = Math.round(L.kicker * 1.7);
        const boxW = Math.min(L.textWidth, ctx.measureText(text).width + padX * 2);
        const top = y - boxH - gap;
        ctx.fillStyle = BRAND.gold;
        ctx.fillRect(L.pad, top, boxW, boxH);
        ctx.fillStyle = BRAND.goldInk;
        ctx.fillText(text, L.pad + padX, top + Math.round((boxH - L.kicker) / 2));
        drawn.kicker = [text];
    }

    for (const b of blocks) {
        ctx.font = b.font;
        ctx.fillStyle = b.color;
        for (const line of b.lines) {
            ctx.fillText(line, L.pad, y);
            y += lineHeight(b.size);
        }
        y += gap;
        drawn[b.key] = b.lines;
    }

    return drawn;
}

/** O nome do ficheiro descarregado: «publicacao-<processo>-<formato>-<largura>x<altura>.png». */
export function fileName(processNumber, post) {
    const safe = String(processNumber || "imovel").replace(/[^A-Za-z0-9._-]+/g, "-");
    return `publicacao-${safe}-${post.format}-${post.width}x${post.height}.png`;
}

/**
 * Quantos caracteres a legenda ainda leva. Conta carateres, não unidades de
 * UTF-16 (um emoji conta 1, como no max: do servidor, que usa mb_strlen).
 */
export function captionLeft(caption, max) {
    return max - Array.from(String(caption || "")).length;
}
