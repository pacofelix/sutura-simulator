(function () {
    'use strict';

    var cfg = window.videoCoreGestureRuns || {};
    var COLORS = [
        { e: 'rgba(180,180,180,0.55)', smooth: '#2271b1', valley: '#d63638' },
        { e: 'rgba(160,160,160,0.45)', smooth: '#00a32a', valley: '#8b0000' },
        { e: 'rgba(140,140,140,0.4)', smooth: '#9b51e0', valley: '#b32d2e' },
        { e: 'rgba(120,120,120,0.35)', smooth: '#e67e22', valley: '#cc1818' },
    ];

    function fetchChartData(runIds, cb) {
        var fd = new FormData();
        fd.append('action', 'videocore_gesture_chart_data');
        fd.append('nonce', cfg.nonce || '');
        fd.append('run_ids', runIds.join(','));
        fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) {
                return r.json();
            })
            .then(function (json) {
                if (!json.success) {
                    cb(new Error((json.data && json.data.message) || 'Error'));
                    return;
                }
                cb(null, json.data);
            })
            .catch(function (err) {
                cb(err);
            });
    }

    function buildDatasets(payload) {
        var datasets = [];
        var runs = payload.runs || [];
        runs.forEach(function (run, idx) {
            var pal = COLORS[idx % COLORS.length];
            var labelBase = run.label || 'Run #' + run.id;
            var showOriginal = runs.length === 1;

            if (showOriginal && run.e && run.e.length) {
                datasets.push({
                    label: labelBase + ' — E original',
                    data: run.frames.map(function (f, i) {
                        return { x: f, y: run.e[i] };
                    }),
                    borderColor: pal.e,
                    backgroundColor: pal.e,
                    borderWidth: 1,
                    pointRadius: 0,
                    tension: 0.1,
                    order: 3,
                });
            }

            var smoothY = run.e_smooth && run.e_smooth.length ? run.e_smooth : run.e;
            if (smoothY && smoothY.length) {
                datasets.push({
                    label: labelBase + ' — E suavizada',
                    data: run.frames.map(function (f, i) {
                        return { x: f, y: smoothY[i] };
                    }),
                    borderColor: pal.smooth,
                    backgroundColor: pal.smooth,
                    borderWidth: runs.length === 1 ? 2.5 : 2,
                    pointRadius: 0,
                    tension: 0.15,
                    order: 2,
                });
            }

            if (run.valleys && run.valleys.length) {
                datasets.push({
                    label: labelBase + ' — valles válidos',
                    data: run.valleys,
                    type: 'scatter',
                    borderColor: pal.valley,
                    backgroundColor: pal.valley,
                    pointRadius: runs.length === 1 ? 7 : 5,
                    pointHoverRadius: 9,
                    order: 1,
                });
            }
        });

        if (payload.threshold_e != null && runs.length === 1 && runs[0].frames.length) {
            var f0 = runs[0].frames[0];
            var f1 = runs[0].frames[runs[0].frames.length - 1];
            datasets.push({
                label: 'Umbral E (' + payload.threshold_e + ')',
                data: [
                    { x: f0, y: payload.threshold_e },
                    { x: f1, y: payload.threshold_e },
                ],
                borderColor: 'rgba(214, 54, 56, 0.45)',
                borderDash: [6, 4],
                borderWidth: 1,
                pointRadius: 0,
                order: 0,
            });
        }

        return datasets;
    }

    function renderChart(canvas, payload) {
        if (!canvas || typeof Chart === 'undefined') {
            return null;
        }
        var ctx = canvas.getContext('2d');
        var datasets = buildDatasets(payload);
        var title =
            payload.runs && payload.runs.length > 1
                ? cfg.i18n.compareTitle || 'Comparación de runs'
                : cfg.i18n.singleTitle || 'Detección de gestos — valles de E';

        return new Chart(ctx, {
            type: 'line',
            data: { datasets: datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'nearest', intersect: false },
                plugins: {
                    title: {
                        display: true,
                        text: title,
                        font: { size: 14 },
                    },
                    legend: {
                        position: 'bottom',
                        labels: { boxWidth: 12, font: { size: 11 } },
                    },
                    tooltip: {
                        callbacks: {
                            label: function (context) {
                                var p = context.raw;
                                if (p && typeof p.x === 'number') {
                                    return (
                                        context.dataset.label +
                                        ': frame ' +
                                        p.x +
                                        ', E=' +
                                        (Math.round(p.y * 10000) / 10000)
                                    );
                                }
                                return context.formattedValue;
                            },
                        },
                    },
                },
                scales: {
                    x: {
                        type: 'linear',
                        title: { display: true, text: cfg.i18n.frameAxis || 'Frame' },
                        ticks: { maxTicksLimit: 14 },
                    },
                    y: {
                        title: {
                            display: true,
                            text: cfg.i18n.energyAxis || 'Energía del movimiento (E)',
                        },
                        beginAtZero: true,
                    },
                },
            },
        });
    }

    function initCanvas(container) {
        var runIds = (container.getAttribute('data-run-ids') || '')
            .split(',')
            .map(function (s) {
                return parseInt(s, 10);
            })
            .filter(function (n) {
                return n > 0;
            });
        if (!runIds.length) {
            return;
        }

        var wrap = document.createElement('div');
        wrap.className = 'videocore-gesture-chart-wrap';
        var canvas = document.createElement('canvas');
        wrap.appendChild(canvas);
        container.appendChild(wrap);

        var status = document.createElement('p');
        status.className = 'videocore-gesture-chart-status';
        status.textContent = cfg.i18n.loading || 'Cargando gráfica…';
        container.appendChild(status);

        fetchChartData(runIds, function (err, data) {
            if (err) {
                status.textContent = err.message || 'Error';
                status.classList.add('videocore-gesture-chart-status--error');
                return;
            }
            status.remove();
            renderChart(canvas, data);
        });
    }

    function initCompareForm() {
        var form = document.getElementById('videocore-gesture-compare-form');
        if (!form) {
            return;
        }
        form.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var ids = [];
            form.querySelectorAll('input[name="compare_run[]"]:checked').forEach(function (el) {
                ids.push(el.value);
            });
            if (ids.length < 1) {
                window.alert(cfg.i18n.pickRuns || 'Selecciona al menos un run.');
                return;
            }
            if (ids.length > 4) {
                window.alert(cfg.i18n.maxRuns || 'Máximo 4 runs a la vez.');
                return;
            }
            var url = new URL(window.location.href);
            url.searchParams.delete('run_id');
            url.searchParams.set('compare', ids.join('-'));
            window.location.href = url.toString();
        });
    }

    function boot() {
        initCompareForm();
        document.querySelectorAll('[data-videocore-chart]').forEach(initCanvas);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
