(function () {
    'use strict';

    var node = document.getElementById('videocore-results-data');
    var canvas = document.getElementById('videocore-results-chart');
    if (!node || !canvas || typeof Chart === 'undefined') {
        return;
    }

    var data;
    try {
        data = JSON.parse(node.textContent || '');
    } catch (e) {
        return;
    }

    function series(row) {
        if (!row || !row.points || !row.points.length) {
            return null;
        }
        return {
            label: row.label || '',
            data: row.points.map(function (point) {
                return { x: point[0], y: point[1] };
            }),
            borderColor: row.color,
            backgroundColor: row.color,
            borderWidth: 2.5,
            pointRadius: 0,
            tension: 0.12,
            spanGaps: true,
            order: 2,
        };
    }

    function detections(row) {
        if (!row || !row.valleys || !row.valleys.length) {
            return null;
        }
        return {
            label: (row.label || '') + ' · detecciones',
            type: 'scatter',
            data: row.valleys.map(function (point) {
                return { x: point[0], y: point[1] };
            }),
            borderColor: row.valleyColor || row.color,
            backgroundColor: row.valleyColor || row.color,
            pointRadius: 7,
            pointHoverRadius: 9,
            order: 1,
        };
    }

    var datasets = [series(data.student), detections(data.student), series(data.expert), detections(data.expert)].filter(Boolean);
    if (!datasets.length) {
        return;
    }

    function clock(value) {
        var total = Math.max(0, Math.round(Number(value) || 0));
        var minutes = Math.floor(total / 60);
        var seconds = total % 60;
        return minutes + ':' + String(seconds).padStart(2, '0');
    }

    new Chart(canvas.getContext('2d'), {
        type: 'line',
        data: { datasets: datasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'nearest', intersect: false },
            plugins: {
                legend: {
                    position: 'bottom',
                    labels: {
                        boxWidth: 14,
                        font: { size: 12 },
                    },
                    onClick: function (event, item, legend) {
                        var chart = legend.chart;
                        var index = item.datasetIndex;
                        chart.setDatasetVisibility(index, !chart.isDatasetVisible(index));
                        chart.update();
                    },
                },
                tooltip: {
                    callbacks: {
                        title: function (items) {
                            var item = items && items[0];
                            return item ? clock(item.parsed.x) : '';
                        },
                        label: function (context) {
                            var y = context.parsed && context.parsed.y;
                            var value = Math.round(y * 1000) / 1000;
                            return context.dataset.label + ': ' + value;
                        },
                    },
                },
            },
            scales: {
                x: {
                    type: 'linear',
                    title: { display: true, text: 'Tiempo' },
                    ticks: {
                        maxTicksLimit: 8,
                        callback: function (value) {
                            return clock(value);
                        },
                    },
                },
                y: {
                    title: { display: true, text: 'Energía del movimiento' },
                    beginAtZero: true,
                },
            },
        },
    });
})();
