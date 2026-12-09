(function () {
    var node = document.getElementById('videocore-history-data');
    var canvas = document.getElementById('videocore-history-chart');
    if (!node || !canvas || typeof Chart === 'undefined') {
        return;
    }

    var payload;
    try {
        payload = JSON.parse(node.textContent || '');
    } catch (error) {
        return;
    }

    var points = Array.isArray(payload.points) ? payload.points : [];
    if (!points.length) {
        return;
    }

    var selected = Number.isInteger(payload.selected) ? payload.selected : points.length - 1;
    var root = document.getElementById('videocore-history');

    function radius(context) {
        return context.dataIndex === selected ? 7 : 3;
    }

    function mark(index) {
        selected = index;
        if (!root) {
            return;
        }
        root.querySelectorAll('button.videocore-history__item').forEach(function (item) {
            item.setAttribute('aria-pressed', Number(item.getAttribute('data-index')) === index ? 'true' : 'false');
        });
    }

    var chart = new Chart(canvas, {
        type: 'line',
        data: {
            labels: points.map(function (point) { return point.label; }),
            datasets: [
                {
                    label: 'Tiempo (s)',
                    data: points.map(function (point) { return point.seconds; }),
                    yAxisID: 'yTime',
                    borderColor: '#245da0',
                    backgroundColor: '#245da0',
                    pointRadius: radius,
                    pointHoverRadius: 8,
                    tension: 0.25,
                },
                {
                    label: 'Movimientos',
                    data: points.map(function (point) { return point.moves; }),
                    yAxisID: 'yMoves',
                    borderColor: '#d99b25',
                    backgroundColor: '#d99b25',
                    pointRadius: radius,
                    pointHoverRadius: 8,
                    tension: 0.25,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            onClick: function (_event, elements) {
                if (!elements.length) {
                    return;
                }
                mark(elements[0].index);
                chart.update();
            },
            plugins: {
                legend: { labels: { color: '#243746' } },
                tooltip: {
                    callbacks: {
                        label: function (item) {
                            if (item.dataset.yAxisID === 'yTime') {
                                return 'Tiempo: ' + item.formattedValue + ' s';
                            }
                            return 'Movimientos: ' + item.formattedValue;
                        },
                    },
                },
            },
            scales: {
                x: {
                    ticks: { color: '#52616b', maxRotation: 45, autoSkip: true },
                    title: { display: true, text: 'Práctica', color: '#243746' },
                },
                yTime: {
                    type: 'linear',
                    position: 'left',
                    beginAtZero: true,
                    ticks: { color: '#245da0' },
                    title: { display: true, text: 'Tiempo (s)', color: '#245da0' },
                    grid: { color: 'rgba(36, 93, 160, 0.12)' },
                },
                yMoves: {
                    type: 'linear',
                    position: 'right',
                    beginAtZero: true,
                    ticks: { color: '#d99b25', precision: 0 },
                    title: { display: true, text: 'Movimientos', color: '#d99b25' },
                    grid: { drawOnChartArea: false },
                },
            },
        },
    });

    if (!root) {
        return;
    }

    root.addEventListener('click', function (event) {
        var button = event.target.closest('button.videocore-history__item');
        if (!button || !root.contains(button)) {
            return;
        }
        var index = Number(button.getAttribute('data-index'));
        if (!Number.isInteger(index) || index < 0 || index >= points.length) {
            return;
        }
        mark(index);
        chart.update();
    });
}());
