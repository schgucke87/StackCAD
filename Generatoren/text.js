// StackCAD Generator-Plugin: 3D-Text aus einer three.js-Schriftart
const FONTS = [
    { value: 'helvetiker_bold.typeface.json',          label: 'Helvetiker Fett' },
    { value: 'helvetiker_regular.typeface.json',       label: 'Helvetiker' },
    { value: 'optimer_bold.typeface.json',             label: 'Optimer Fett' },
    { value: 'optimer_regular.typeface.json',          label: 'Optimer' },
    { value: 'gentilis_bold.typeface.json',            label: 'Gentilis Fett' },
    { value: 'gentilis_regular.typeface.json',         label: 'Gentilis' },
    { value: 'droid/droid_sans_bold.typeface.json',    label: 'Droid Sans Fett' },
    { value: 'droid/droid_sans_regular.typeface.json', label: 'Droid Sans' },
    { value: 'droid/droid_serif_bold.typeface.json',   label: 'Droid Serif Fett' }
];

// Zeichen, die die Schrift nicht kennt, ersetzen (ä -> ae) oder weglassen
function sanitizeForFont(line, font) {
    const repl = { 'ä': 'ae', 'ö': 'oe', 'ü': 'ue', 'Ä': 'Ae', 'Ö': 'Oe', 'Ü': 'Ue', 'ß': 'ss', '€': 'EUR' };
    return [...line].map(ch => {
        if (font.data.glyphs[ch]) return ch;
        return repl[ch] !== undefined ? repl[ch] : '';
    }).join('');
}

export default {
    name: 'Textgenerator',
    icon: '🔤',
    description: 'Erzeugt 3D-Text, auch mehrzeilig.',
    params: [
        { key: 'text',    label: 'Text (mehrere Zeilen möglich)', type: 'textarea', default: 'Hallo' },
        { key: 'font',    label: 'Schriftart',          type: 'select', default: FONTS[0].value, options: FONTS },
        { key: 'size',    label: 'Schrifthöhe (mm)',    type: 'number', default: 20, min: 2,   max: 200, step: 1 },
        { key: 'depth',   label: 'Dicke (mm)',          type: 'number', default: 5,  min: 0.5, max: 100, step: 0.5 },
        { key: 'upright', label: 'Aufrecht stehend (statt flach liegend)', type: 'checkbox', default: false }
    ],

    async generate(p, { THREE, BufferGeometryUtils, TextGeometry, loadFont }) {
        if (!p.text.trim()) throw new Error('Bitte einen Text eingeben.');

        let font;
        try {
            font = await loadFont(p.font);
        } catch (e) {
            throw new Error('Schriftart konnte nicht geladen werden (Internetverbindung?).');
        }

        const lines = p.text.split('\n').map(l => sanitizeForFont(l, font)).filter(l => l.trim() !== '');
        if (lines.length === 0) throw new Error('Keine darstellbaren Zeichen gefunden.');

        const lineHeight = p.size * 1.35;
        const geos = lines.map((line, i) => {
            const g = new TextGeometry(line, { font, size: p.size, depth: p.depth, height: p.depth, curveSegments: 6, bevelEnabled: false });
            g.computeBoundingBox();
            const bb = g.boundingBox;
            g.translate(-(bb.min.x + bb.max.x) / 2, -i * lineHeight, 0);
            return g;
        });

        const geometry = geos.length === 1 ? geos[0] : BufferGeometryUtils.mergeGeometries(geos, false);
        geometry.center();
        if (!p.upright) geometry.rotateX(-Math.PI / 2);
        geometry.computeVertexNormals();

        const preview = lines[0].length > 16 ? lines[0].slice(0, 16) + '…' : lines[0];
        return { geometry, name: `Text "${preview}"` };
    }
};
