// StackCAD Generator-Plugin: Stirnrad mit optionaler Wellenbohrung
export default {
    name: 'Zahnrad',
    icon: '⚙️',
    description: 'Einfaches Stirnrad mit trapezförmigen Zähnen.',
    params: [
        { key: 'teeth',  label: 'Anzahl Zähne',                   type: 'number', default: 16,  min: 6,   max: 64,  step: 1 },
        { key: 'module', label: 'Modul (Größe)',                  type: 'number', default: 1.5, min: 0.5, max: 5,   step: 0.5 },
        { key: 'height', label: 'Dicke (Höhe in mm)',             type: 'number', default: 10,  min: 2,   max: 50,  step: 1 },
        { key: 'hole',   label: 'Wellenbohrung-Durchmesser (mm)', type: 'number', default: 6,   min: 0,   max: 30,  step: 1 },
        { key: 'upright', label: 'Aufrecht stehend (statt flach liegend)', type: 'checkbox', default: false }
    ],

    generate(p, { THREE }) {
        const teeth = Math.round(p.teeth);
        const pitchRadius = (teeth * p.module) / 2;
        const outerRadius = pitchRadius + p.module;
        const rootRadius = pitchRadius - 1.25 * p.module;

        const shape = new THREE.Shape();
        const angleStep = (Math.PI * 2) / teeth;
        const pt = (a, r) => new THREE.Vector2(Math.cos(a) * r, Math.sin(a) * r);

        for (let i = 0; i < teeth; i++) {
            const a0 = i * angleStep;
            const p0 = pt(a0, rootRadius);
            const p1 = pt(a0 + angleStep * 0.25, outerRadius);
            const p2 = pt(a0 + angleStep * 0.5, outerRadius);
            const p3 = pt(a0 + angleStep * 0.75, rootRadius);
            const p4 = pt(a0 + angleStep, rootRadius);
            if (i === 0) shape.moveTo(p0.x, p0.y);
            shape.lineTo(p1.x, p1.y);
            shape.lineTo(p2.x, p2.y);
            shape.lineTo(p3.x, p3.y);
            shape.lineTo(p4.x, p4.y);
        }

        if (p.hole > 0 && p.hole / 2 < rootRadius) {
            const holePath = new THREE.Path();
            holePath.absarc(0, 0, p.hole / 2, 0, Math.PI * 2, true);
            shape.holes.push(holePath);
        }

        const geometry = new THREE.ExtrudeGeometry(shape, {
            depth: p.height, bevelEnabled: true, bevelSegments: 2, steps: 1, bevelSize: 0.5, bevelThickness: 0.5
        });
        geometry.center();
        // Standard: flach liegend (Zahnfläche auf der Arbeitsfläche), wie für den 3D-Druck üblich
        if (!p.upright) geometry.rotateX(-Math.PI / 2);
        geometry.computeVertexNormals();
        return { geometry, name: `Zahnrad Z${teeth}` };
    }
};
