{{-- Report chart → PNG for the printed / exported PDF. Redrawn sharper (3x) on a white background with dark text, then put back as it was. --}}
<script>
    window.bbChartImage = function () {
        const box = document.querySelector('.bb-report-chart');
        const canvas = box && box.querySelector('canvas');
        if (! canvas || ! canvas.width || ! canvas.height) return null;
        let chart = null;
        try { chart = window.Alpine && Alpine.$data(box).getChart ? Alpine.$data(box).getChart() : null; } catch (e) {}
        const saved = [];
        const set = (obj, key, value) => { if (obj) { saved.push([obj, key, obj[key]]); obj[key] = value; } };
        if (chart) {
            const o = chart.options;
            set(o, 'devicePixelRatio', 3);
            set(o, 'animation', false);
            Object.values(o.scales || {}).forEach((s) => {
                set(s.ticks, 'color', '#374151');
                set(s.grid, 'color', '#e5e7eb');
            });
            set(o.plugins?.legend?.labels, 'color', '#374151');
            chart.resize();
            chart.update('none');
        }
        const out = document.createElement('canvas');
        out.width = canvas.width;
        out.height = canvas.height;
        const ctx = out.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, out.width, out.height);
        ctx.drawImage(canvas, 0, 0);
        const png = out.toDataURL('image/png');
        if (chart) {
            saved.reverse().forEach(([obj, key, value]) => { if (value === undefined) delete obj[key]; else obj[key] = value; });
            chart.resize();
            chart.update('none');
        }
        return png;
    };
    // Sent along with the action's own request (deferred update), never on its own.
    window.bbChartSnap = function ($wire) {
        let png = null;
        try { png = window.bbChartImage(); } catch (e) {}
        $wire.set('chartImage', png, false);
    };
</script>
