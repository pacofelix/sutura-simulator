(function () {
    'use strict';

    var root = document.getElementById('videocore-detail');
    var player = document.getElementById('videocore-student-player');
    var meta = document.getElementById('videocore-segment-meta');
    var prevBtn = document.getElementById('videocore-segment-prev');
    var nextBtn = document.getElementById('videocore-segment-next');
    var allBtn = document.getElementById('videocore-play-all');
    var strip = document.getElementById('videocore-film');
    var zoomBtn = document.getElementById('videocore-film-zoom');
    var energy = document.getElementById('videocore-energy');
    var expertPick = document.getElementById('videocore-expert-pick');
    var expertPlayer = document.getElementById('videocore-expert-player');

    var buttons = strip ? [].slice.call(strip.querySelectorAll('.videocore-film__seg')) : [];
    var active = -1;
    var mode = 'idle';
    var playhead = null;
    var range = null;
    var chart = null;
    var lastDraw = 0;
    var chartLayout = 'offset';
    var bandSplit = null;
    var applyChartLayout = function (mode) {
        chartLayout = mode;
        syncLayoutButtons();
    };

    function clock(value) {
        var total = Math.max(0, Math.round(Number(value) || 0));
        var minutes = Math.floor(total / 60);
        var seconds = total % 60;
        return minutes + ':' + String(seconds).padStart(2, '0');
    }

    function durationText(value) {
        var total = Math.max(0, Math.round(Number(value) || 0));
        if (total < 60) {
            return total + ' s';
        }
        return clock(total);
    }

    function buttonAt(index) {
        return buttons[index] || null;
    }

    function describe(button) {
        if (!button) {
            return 'Selecciona un segmento de la tira o reproduce toda la secuencia.';
        }
        return button.dataset.id + ' — ' + (Number(button.dataset.index) + 1) + ' de ' + button.dataset.total
            + '; inicio ' + clock(button.dataset.start)
            + '; fin ' + clock(button.dataset.end)
            + '; duración ' + durationText(button.dataset.duration);
    }

    function setPressed(index) {
        buttons.forEach(function (button, position) {
            var on = position === index;
            button.classList.toggle('is-active', on);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        if (prevBtn) {
            prevBtn.disabled = index <= 0;
        }
        if (nextBtn) {
            nextBtn.disabled = index < 0 || index >= buttons.length - 1;
        }
    }

    function highlight(button) {
        range = button
            ? { start: Number(button.dataset.start), end: Number(button.dataset.layoutEnd) }
            : null;
        drawChart();
    }

    function drawChart(force) {
        if (!chart) {
            return;
        }
        var now = Date.now();
        if (!force && now - lastDraw < 180) {
            return;
        }
        lastDraw = now;
        chart.draw();
    }

    function loadStudent(url, at) {
        if (!player || !url) {
            return;
        }
        var same = player.getAttribute('src') === url;
        if (!same) {
            player.src = url;
            player.load();
        }
        if (at > 0.05) {
            var seek = function () {
                player.currentTime = at;
                player.removeEventListener('loadedmetadata', seek);
            };
            if (player.readyState >= 1 && same) {
                player.currentTime = at;
            } else {
                player.addEventListener('loadedmetadata', seek);
            }
        }
    }

    function selectSegment(index) {
        var button = buttonAt(index);
        if (!button) {
            return;
        }
        active = index;
        mode = 'segment';
        setPressed(index);
        highlight(button);
        playhead = Number(button.dataset.start);
        if (meta) {
            meta.textContent = describe(button);
        }
        loadStudent(button.dataset.url, 0);
        button.scrollIntoView({ inline: 'nearest', block: 'nearest' });
        drawChart(true);
    }

    function playAll(at) {
        if (!player || !root || !root.dataset.fullUrl) {
            return;
        }
        mode = 'full';
        active = -1;
        setPressed(-1);
        highlight(null);
        playhead = at || 0;
        if (meta) {
            meta.textContent = 'Secuencia completa del intervalo analizado.';
        }
        if (prevBtn) {
            prevBtn.disabled = true;
        }
        if (nextBtn) {
            nextBtn.disabled = true;
        }
        loadStudent(root.dataset.fullUrl, at || 0);
        drawChart(true);
    }

    function segmentAt(time) {
        var found = null;
        buttons.forEach(function (button) {
            var start = Number(button.dataset.start);
            var end = Number(button.dataset.layoutEnd);
            if (time >= start && time < end) {
                found = button;
            }
        });
        return found;
    }

    function followFullPlayback() {
        if (!player || mode !== 'full') {
            return;
        }
        playhead = player.currentTime;
        var button = segmentAt(playhead);
        var index = button ? Number(button.dataset.index) : -1;
        if (index !== active) {
            active = index;
            setPressed(index);
            highlight(button);
            if (meta) {
                meta.textContent = button
                    ? describe(button)
                    : 'Intervalo sin movimiento detectado.';
            }
            if (button) {
                button.scrollIntoView({ inline: 'nearest', block: 'nearest' });
            }
        }
        drawChart();
    }

    function followSegmentPlayback() {
        if (!player || mode !== 'segment') {
            return;
        }
        var button = buttonAt(active);
        if (!button) {
            return;
        }
        var end = Number(button.dataset.layoutEnd);
        playhead = Math.min(end, Number(button.dataset.start) + player.currentTime);
        drawChart();
    }

    if (strip) {
        strip.addEventListener('click', function (event) {
            var button = event.target.closest('.videocore-film__seg');
            if (!button || !strip.contains(button)) {
                return;
            }
            selectSegment(Number(button.dataset.index));
        });
        strip.addEventListener('keydown', function (event) {
            if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') {
                return;
            }
            event.preventDefault();
            var next = active < 0 ? 0 : active + (event.key === 'ArrowRight' ? 1 : -1);
            if (next >= 0 && next < buttons.length) {
                selectSegment(next);
            }
        });
    }

    if (zoomBtn && strip) {
        zoomBtn.addEventListener('click', function () {
            var wide = strip.classList.toggle('is-wide');
            zoomBtn.setAttribute('aria-pressed', wide ? 'true' : 'false');
            zoomBtn.textContent = wide ? 'Ajustar escala' : 'Ampliar escala';
        });
    }

    if (prevBtn) {
        prevBtn.addEventListener('click', function () {
            if (active > 0) {
                selectSegment(active - 1);
            }
        });
    }
    if (nextBtn) {
        nextBtn.addEventListener('click', function () {
            if (active >= 0 && active < buttons.length - 1) {
                selectSegment(active + 1);
            }
        });
    }
    if (allBtn) {
        allBtn.addEventListener('click', function () {
            playAll(0);
        });
    }
    if (player) {
        player.addEventListener('timeupdate', function () {
            if (mode === 'full') {
                followFullPlayback();
            } else {
                followSegmentPlayback();
            }
        });
    }

    if (expertPick && expertPlayer) {
        if (expertPick.value) {
            expertPlayer.src = expertPick.value;
            expertPlayer.load();
        }
        expertPick.addEventListener('change', function () {
            expertPlayer.src = expertPick.value;
            expertPlayer.load();
        });
    }

    var syncBtn = document.getElementById('videocore-sync');
    var linked = false;
    var leader = null;
    var syncOffset = 0;
    var echo = { student: false, expert: false };
    var echoTimer = { student: 0, expert: 0 };

    function videoKey(video) {
        return video === player ? 'student' : 'expert';
    }

    function otherVideo(video) {
        return video === player ? expertPlayer : player;
    }

    function mediaReady(video) {
        return !!(video && video.getAttribute('src') && video.readyState >= 1);
    }

    function clampTime(video, time) {
        var duration = video.duration;
        var next = Math.max(0, time);
        if (isFinite(duration) && duration > 0) {
            next = Math.min(next, Math.max(0, duration - 0.05));
        }
        return next;
    }

    function releaseEcho(key) {
        echo[key] = false;
        window.clearTimeout(echoTimer[key]);
    }

    function holdEcho(key) {
        echo[key] = true;
        window.clearTimeout(echoTimer[key]);
        echoTimer[key] = window.setTimeout(function () {
            echo[key] = false;
        }, 700);
    }

    function recaptureOffset() {
        if (!linked || !mediaReady(player) || !mediaReady(expertPlayer)) {
            return;
        }
        syncOffset = expertPlayer.currentTime - player.currentTime;
        if (leader && !leader.paused) {
            mirror(leader);
        }
    }

    function mirror(source, slack) {
        var sourceKey = videoKey(source);
        var target = otherVideo(source);
        var targetKey = videoKey(target);
        if (!linked || echo[sourceKey] || !mediaReady(source) || !mediaReady(target)) {
            return;
        }
        var desired = clampTime(target, source === player ? source.currentTime + syncOffset : source.currentTime - syncOffset);
        var didSeek = Math.abs(target.currentTime - desired) > (slack || 0.25);
        echo[targetKey] = true;
        if (didSeek) {
            holdEcho(targetKey);
            target.currentTime = desired;
        }
        if (target.playbackRate !== source.playbackRate) {
            target.playbackRate = source.playbackRate;
        }
        if (source.paused) {
            if (!target.paused) {
                target.pause();
            }
        } else if (target.paused && target.currentTime < (isFinite(target.duration) ? target.duration - 0.08 : target.currentTime + 1)) {
            var pending = target.play();
            if (pending && pending.catch) {
                pending.catch(function () {});
            }
        }
        if (!didSeek) {
            echo[targetKey] = false;
        }
    }

    function lead(source, fromTime) {
        if (!linked || !source) {
            return;
        }
        if (echo[videoKey(source)]) {
            return;
        }
        if (fromTime && leader && source !== leader) {
            return;
        }
        if (!fromTime) {
            leader = source;
        }
        mirror(source, fromTime ? 0.45 : 0.2);
    }

    function bindSync(video) {
        if (!video) {
            return;
        }
        var key = videoKey(video);
        video.addEventListener('play', function () { lead(video, false); });
        video.addEventListener('pause', function () { lead(video, false); });
        video.addEventListener('seeking', function () { lead(video, false); });
        video.addEventListener('ratechange', function () { lead(video, false); });
        video.addEventListener('ended', function () {
            if (!linked || echo[key]) {
                return;
            }
            var target = otherVideo(video);
            if (target && !target.paused) {
                holdEcho(videoKey(target));
                target.pause();
            }
        });
        video.addEventListener('seeked', function () {
            if (echo[key]) {
                releaseEcho(key);
            }
        });
        video.addEventListener('timeupdate', function () { lead(video, true); });
        video.addEventListener('loadedmetadata', recaptureOffset);
    }

    function setLinked(next) {
        linked = next;
        if (!syncBtn) {
            return;
        }
        syncBtn.setAttribute('aria-pressed', linked ? 'true' : 'false');
        syncBtn.setAttribute('aria-label', linked ? 'Desactivar la sincronización' : 'Sincronizar los dos videos');
        if (!linked) {
            leader = null;
            return;
        }
        recaptureOffset();
        if (player && !player.paused) {
            leader = player;
            mirror(player);
        } else if (expertPlayer && !expertPlayer.paused) {
            leader = expertPlayer;
            mirror(expertPlayer);
        } else {
            leader = player;
        }
    }

    if (syncBtn && player && expertPlayer) {
        bindSync(player);
        bindSync(expertPlayer);
        syncBtn.addEventListener('click', function () {
            setLinked(!linked);
        });
    }

    function syncLayoutButtons() {
        var overlayBtn = document.getElementById('videocore-chart-overlay');
        var offsetBtn = document.getElementById('videocore-chart-offset');
        if (overlayBtn) {
            overlayBtn.setAttribute('aria-pressed', chartLayout === 'overlay' ? 'true' : 'false');
        }
        if (offsetBtn) {
            offsetBtn.setAttribute('aria-pressed', chartLayout === 'offset' ? 'true' : 'false');
        }
        if (energy) {
            energy.classList.toggle('is-offset', chartLayout === 'offset');
        }
    }

    var overlayBtn = document.getElementById('videocore-chart-overlay');
    var offsetBtn = document.getElementById('videocore-chart-offset');
    if (overlayBtn) {
        overlayBtn.addEventListener('click', function () {
            applyChartLayout('overlay');
        });
    }
    if (offsetBtn) {
        offsetBtn.addEventListener('click', function () {
            applyChartLayout('offset');
        });
    }

    function bootChart() {
        var node = document.getElementById('videocore-results-data');
        var canvas = document.getElementById('videocore-results-chart');
        if (!node || !canvas || typeof Chart === 'undefined' || chart) {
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

        var sources = [series(data.student), detections(data.student), series(data.expert), detections(data.expert)];
        var hasExpert = !!(sources[2] || sources[3]);
        if (!hasExpert) {
            chartLayout = 'overlay';
            var layoutBox = document.querySelector('.videocore-energy__layout');
            if (layoutBox) {
                layoutBox.hidden = true;
            }
        }
        if (!sources.filter(Boolean).length) {
            return;
        }

        function bounds(dataset) {
            var min = Infinity;
            var max = -Infinity;
            if (!dataset) {
                return null;
            }
            dataset.data.forEach(function (point) {
                if (point.y === null || point.y === undefined) {
                    return;
                }
                min = Math.min(min, point.y);
                max = Math.max(max, point.y);
            });
            if (min === Infinity) {
                return null;
            }
            return { min: min, max: max };
        }

        function shifted(dataset, amount) {
            if (!dataset) {
                return null;
            }
            var next = Object.assign({}, dataset);
            next.data = dataset.data.map(function (point) {
                return { x: point.x, y: point.y + amount, raw: point.y };
            });
            return next;
        }

        function viewDatasets(mode) {
            var amount = 0;
            bandSplit = null;
            if (mode === 'offset' && sources[2]) {
                var studentBounds = bounds(sources[0]);
                var expertBounds = bounds(sources[2]);
                if (studentBounds && expertBounds) {
                    var span = Math.max(0.2, studentBounds.max - Math.min(0, studentBounds.min));
                    var gap = Math.max(0.25, span * 0.45);
                    amount = studentBounds.max + gap - expertBounds.min;
                    bandSplit = studentBounds.max + gap / 2;
                }
            }
            return [shifted(sources[0], 0), shifted(sources[1], 0), shifted(sources[2], amount), shifted(sources[3], amount)].filter(Boolean);
        }

        chart = new Chart(canvas.getContext('2d'), {
            type: 'line',
            data: { datasets: viewDatasets(chartLayout) },
            plugins: [{
                id: 'videocorePlayhead',
                beforeDatasetsDraw: function (instance) {
                    if (bandSplit === null || !instance.scales.y || !instance.chartArea) {
                        return;
                    }
                    var area = instance.chartArea;
                    var splitY = instance.scales.y.getPixelForValue(bandSplit);
                    var ctx = instance.ctx;
                    ctx.save();
                    ctx.fillStyle = 'rgba(36, 93, 160, 0.06)';
                    ctx.fillRect(area.left, splitY, area.right - area.left, area.bottom - splitY);
                    ctx.fillStyle = 'rgba(39, 128, 91, 0.08)';
                    ctx.fillRect(area.left, area.top, area.right - area.left, splitY - area.top);
                    ctx.strokeStyle = '#c5d0d8';
                    ctx.lineWidth = 1;
                    ctx.beginPath();
                    ctx.moveTo(area.left, splitY);
                    ctx.lineTo(area.right, splitY);
                    ctx.stroke();
                    ctx.restore();
                },
                afterDraw: function (instance) {
                    var area = instance.chartArea;
                    var scale = instance.scales.x;
                    if (!area || !scale) {
                        return;
                    }
                    var ctx = instance.ctx;
                    ctx.save();
                    if (bandSplit !== null && instance.scales.y) {
                        var splitY = instance.scales.y.getPixelForValue(bandSplit);
                        ctx.font = '600 12px sans-serif';
                        ctx.textBaseline = 'top';
                        ctx.fillStyle = '#245da0';
                        ctx.fillText('Estudiante', area.left + 8, splitY + 6);
                        ctx.fillStyle = '#27805b';
                        ctx.textBaseline = 'bottom';
                        ctx.fillText('Referencia', area.left + 8, splitY - 6);
                    }
                    if (range) {
                        var x0 = scale.getPixelForValue(range.start);
                        var x1 = scale.getPixelForValue(range.end);
                        ctx.fillStyle = 'rgba(36, 93, 160, 0.16)';
                        ctx.fillRect(x0, area.top, Math.max(2, x1 - x0), area.bottom - area.top);
                    }
                    if (playhead !== null) {
                        var x = scale.getPixelForValue(playhead);
                        ctx.strokeStyle = '#0b2a3d';
                        ctx.lineWidth = 2;
                        ctx.beginPath();
                        ctx.moveTo(x, area.top);
                        ctx.lineTo(x, area.bottom);
                        ctx.stroke();
                    }
                    ctx.restore();
                },
            }],
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                interaction: { mode: 'nearest', intersect: false },
                onClick: function (event, elements, instance) {
                    var scale = instance.scales.x;
                    if (!scale || event.x === undefined) {
                        return;
                    }
                    var time = scale.getValueForPixel(event.x);
                    if (time === null || time < 0) {
                        return;
                    }
                    var button = segmentAt(time);
                    if (button) {
                        selectSegment(Number(button.dataset.index));
                        return;
                    }
                    playAll(time);
                },
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: { boxWidth: 14, font: { size: 12 } },
                        onClick: function (event, item, legend) {
                            var instance = legend.chart;
                            instance.setDatasetVisibility(item.datasetIndex, !instance.isDatasetVisible(item.datasetIndex));
                            instance.update();
                        },
                    },
                    tooltip: {
                        callbacks: {
                            title: function (items) {
                                var item = items && items[0];
                                return item ? clock(item.parsed.x) : '';
                            },
                            label: function (context) {
                                var raw = context.raw && context.raw.raw !== undefined ? context.raw.raw : (context.parsed && context.parsed.y);
                                return context.dataset.label + ': ' + (Math.round(raw * 1000) / 1000);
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
                        ticks: { display: chartLayout !== 'offset' },
                    },
                },
            },
        });
        applyChartLayout = function (mode) {
            chartLayout = mode;
            syncLayoutButtons();
            chart.data.datasets = viewDatasets(mode);
            chart.options.scales.y.ticks.display = mode !== 'offset';
            chart.update();
            chart.resize();
        };
        syncLayoutButtons();
    }

    if (energy) {
        energy.addEventListener('toggle', function () {
            if (!energy.open) {
                return;
            }
            bootChart();
            if (chart) {
                chart.resize();
            }
        });
    }
})();
