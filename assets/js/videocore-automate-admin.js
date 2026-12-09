(function () {
    'use strict';

    var cfg = window.videoCoreAutomateAdmin || {};

    function initTabs() {
        var tabs = document.querySelectorAll('[data-videocore-automate-tab]');
        var panels = document.querySelectorAll('[data-videocore-automate-panel]');
        if (!tabs.length) {
            return;
        }

        function show(panelId) {
            panels.forEach(function (panel) {
                panel.hidden = panel.getAttribute('data-videocore-automate-panel') !== panelId;
            });
            tabs.forEach(function (tab) {
                var active = tab.getAttribute('data-videocore-automate-tab') === panelId;
                tab.classList.toggle('nav-tab-active', active);
                tab.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            if (panelId === 'results' && cfg.results && cfg.results.length) {
                var first = document.querySelector('.videocore-automate-results-list button');
                if (first && !document.querySelector('.videocore-automate-results-list button.is-active')) {
                    first.click();
                }
            }
        }

        tabs.forEach(function (tab) {
            tab.addEventListener('click', function (ev) {
                ev.preventDefault();
                show(tab.getAttribute('data-videocore-automate-tab'));
            });
        });

        var hash = (window.location.hash || '').replace('#', '');
        if (hash === 'results') {
            show('results');
        }
    }

    function initBatch() {
        var btn = document.getElementById('videocore-automate-run');
        var log = document.getElementById('videocore-automate-log');
        if (!btn || !log) {
            return;
        }
        btn.addEventListener('click', function () {
            btn.disabled = true;
            log.textContent = cfg.i18n.batchRunning || 'Ejecutando…';
            var fd = new FormData();
            fd.append('action', 'videocore_automate_batch');
            fd.append('nonce', cfg.batchNonce || '');
            fd.append('workers', document.getElementById('videocore-automate-workers').value || '3');
            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) {
                    return r.text().then(function (text) {
                        var trimmed = (text || '').trim();
                        if (!trimmed) {
                            throw new Error(cfg.i18n.batchEmpty || 'Sin respuesta');
                        }
                        return JSON.parse(trimmed);
                    });
                })
                .then(function (json) {
                    log.textContent = JSON.stringify(json, null, 2);
                })
                .catch(function (err) {
                    log.textContent = String(err);
                })
                .finally(function () {
                    btn.disabled = false;
                });
        });
    }

    function seriesPoints(frames, values) {
        return frames.map(function (frame, index) {
            return { x: frame, y: values[index] };
        });
    }

    function renderChart(container, payload) {
        if (!container || typeof Chart === 'undefined') {
            return;
        }
        container.innerHTML = '';
        var wrap = document.createElement('div');
        wrap.className = 'videocore-gesture-chart-wrap';
        var canvas = document.createElement('canvas');
        wrap.appendChild(canvas);
        container.appendChild(wrap);

        var runs = payload.runs || [];
        var run = runs[0];
        if (!run) {
            return;
        }

        var comparing = runs.length > 1;
        container.classList.toggle('is-compare', comparing);
        var palettes = [
            { smooth: '#2271b1', valley: '#d63638', threshold: '#2271b1', dash: [6, 4] },
            { smooth: '#27805b', valley: '#b45309', threshold: '#27805b', dash: [2, 3] },
        ];
        var datasets = [];
        var yMax = 0;

        function watch(points) {
            points.forEach(function (point) {
                if (point && typeof point.y === 'number' && point.y > yMax) {
                    yMax = point.y;
                }
            });
        }

        if (run.e && run.e.length) {
            var original = seriesPoints(run.frames, run.e);
            watch(original);
            datasets.push({
                label: comparing ? 'E original' : ((run.label || 'Run') + ' — E original'),
                data: original,
                borderColor: 'rgba(180,180,180,0.9)',
                borderWidth: 1,
                pointRadius: 0,
                tension: 0.1,
            });
        }

        runs.forEach(function (item, index) {
            var pal = palettes[index] || palettes[0];
            var name = comparing ? (item.label || 'Serie') : (item.label || 'Run');
            var smoothY = item.e_smooth && item.e_smooth.length ? item.e_smooth : item.e;
            var smooth = seriesPoints(item.frames, smoothY);
            watch(smooth);
            datasets.push({
                label: name + ' — E suavizada',
                data: smooth,
                borderColor: pal.smooth,
                borderWidth: 2.5,
                pointRadius: 0,
                tension: 0.15,
            });
            if (item.valleys && item.valleys.length) {
                watch(item.valleys);
                datasets.push({
                    label: name + ' — valles',
                    data: item.valleys,
                    type: 'scatter',
                    borderColor: pal.valley,
                    backgroundColor: pal.valley,
                    pointRadius: 6,
                });
            }
            var threshold = item.threshold_e != null ? item.threshold_e : (comparing ? null : payload.threshold_e);
            if (threshold != null && item.frames && item.frames.length) {
                if (threshold > yMax) {
                    yMax = threshold;
                }
                var thresholdLine = {
                    label: comparing ? (name + ' — umbral') : ('Umbral E (' + threshold + ')'),
                    data: [
                        { x: item.frames[0], y: threshold },
                        { x: item.frames[item.frames.length - 1], y: threshold },
                    ],
                    borderDash: pal.dash,
                    borderWidth: 1,
                    pointRadius: 0,
                };
                if (comparing) {
                    thresholdLine.borderColor = pal.threshold;
                }
                datasets.push(thresholdLine);
            }
        });

        if (payload.crop_frame != null && run.frames && run.frames.length) {
            datasets.push({
                label: cfg.i18n.cropLine || 'Inicio de la pausa',
                data: [
                    { x: payload.crop_frame, y: 0 },
                    { x: payload.crop_frame, y: yMax || 1 },
                ],
                borderColor: '#d99b25',
                borderDash: [2, 2],
                borderWidth: 1.5,
                pointRadius: 0,
            });
        }

        new Chart(canvas.getContext('2d'), {
            type: 'line',
            data: { datasets: datasets },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    title: {
                        display: true,
                        text: cfg.i18n.chartTitle || 'Valles de E',
                    },
                    legend: { position: 'bottom' },
                },
                scales: {
                    x: {
                        type: 'linear',
                        title: { display: true, text: 'Frame' },
                    },
                    y: {
                        title: { display: true, text: 'E' },
                        beginAtZero: true,
                    },
                },
            },
        });
    }

    function paintNotes(list, notes, smoothTag) {
        list.innerHTML = '';
        if (notes && notes.length) {
            notes.forEach(function (text) {
                var item = document.createElement('li');
                item.textContent = text;
                list.appendChild(item);
            });
            return;
        }
        if (smoothTag) {
            var single = document.createElement('li');
            var code = document.createElement('code');
            code.textContent = smoothTag;
            single.appendChild(code);
            list.appendChild(single);
        }
    }

    function normalizeMediaUrl(url) {
        return String(url || '').replace(/&amp;/g, '&');
    }

    function loadVideoPlayer(video, playUrl, labelEl, name) {
        if (!video || !playUrl) {
            return;
        }
        playUrl = normalizeMediaUrl(playUrl);
        video.pause();
        if (labelEl && name) {
            labelEl.textContent = (cfg.i18n.nowPlaying || 'Reproduciendo:') + ' ' + name;
            labelEl.classList.remove('videocore-automate-segment-now--error');
        }

        var current = video.currentSrc || video.getAttribute('src') || '';
        if (current === playUrl) {
            video.currentTime = 0;
            video.play().catch(function () {});
            return;
        }

        video.src = playUrl;
        video.load();
        video.play().catch(function () {
            /* autoplay blocked until user interacts — usar controles nativos */
        });
    }

    function bindVideoPlayerErrors(video, labelEl) {
        if (!video || video.dataset.videocoreBound) {
            return;
        }
        video.dataset.videocoreBound = '1';
        video.addEventListener('error', function () {
            if (!labelEl) {
                return;
            }
            labelEl.textContent = cfg.i18n.videoError || 'No se pudo reproducir el segmento.';
            labelEl.classList.add('videocore-automate-segment-now--error');
        });
    }

    function buildSegmentPlayer(segments) {
        var wrap = document.createElement('div');
        wrap.className = 'videocore-automate-segment-player';

        var video = document.createElement('video');
        video.className = 'videocore-automate-segment-video';
        video.controls = true;
        video.playsInline = true;
        video.preload = 'auto';
        wrap.appendChild(video);

        var now = document.createElement('p');
        now.className = 'videocore-automate-segment-now';
        wrap.appendChild(now);

        bindVideoPlayerErrors(video, now);

        if (segments.length) {
            var firstUrl = segments[0].play_url || segments[0].url;
            loadVideoPlayer(video, firstUrl, now, segments[0].name);
        }

        return { wrap: wrap, video: video, now: now };
    }

    function initResults() {
        var list = document.querySelector('.videocore-automate-results-list');
        var detail = document.getElementById('videocore-automate-detail');
        if (!list || !detail) {
            return;
        }

        list.addEventListener('click', function (ev) {
            var btn = ev.target.closest('button[data-result-key]');
            if (!btn) {
                return;
            }
            list.querySelectorAll('button.is-active').forEach(function (b) {
                b.classList.remove('is-active');
            });
            btn.classList.add('is-active');

            detail.innerHTML = '<p>' + (cfg.i18n.loading || 'Cargando…') + '</p>';

            var fd = new FormData();
            fd.append('action', 'videocore_automate_result_detail');
            fd.append('nonce', cfg.adminNonce || '');
            fd.append('result_key', btn.getAttribute('data-result-key'));

            fetch(cfg.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                .then(function (r) {
                    return r.json();
                })
                .then(function (json) {
                    if (!json.success) {
                        throw new Error((json.data && json.data.message) || 'Error');
                    }
                    var d = json.data;
                    detail.innerHTML = '';

                    var h = document.createElement('h3');
                    h.textContent = d.label || '';
                    detail.appendChild(h);

                    var manualBtn = null;
                    var manualStatus = null;
                    if (cfg.manualEnabled) {
                        var manualRow = document.createElement('p');
                        manualRow.className = 'videocore-automate-manual';
                        manualBtn = document.createElement('button');
                        manualBtn.type = 'button';
                        manualBtn.className = 'button';
                        manualBtn.textContent = d.has_manual
                            ? (cfg.i18n.manualAgain || 'Volver a calcular el método manual')
                            : (cfg.i18n.manualRun || 'Calcular con el método manual');
                        var manualHint = document.createElement('span');
                        manualHint.className = 'description';
                        manualHint.textContent = cfg.i18n.manualHint || '';
                        manualRow.appendChild(manualBtn);
                        manualRow.appendChild(document.createTextNode(' '));
                        manualRow.appendChild(manualHint);
                        detail.appendChild(manualRow);

                        manualStatus = document.createElement('p');
                        manualStatus.className = 'videocore-gesture-chart-status';
                        manualStatus.hidden = true;
                        detail.appendChild(manualStatus);
                    }

                    var notes = document.createElement('ul');
                    notes.className = 'videocore-automate-notes';
                    paintNotes(notes, d.notes, d.smooth_tag);
                    detail.appendChild(notes);

                    var chartBox = document.createElement('div');
                    chartBox.className = 'videocore-gesture-chart-panel';
                    detail.appendChild(chartBox);
                    renderChart(chartBox, d.chart || {});

                    if (manualBtn) manualBtn.addEventListener('click', function () {
                        manualBtn.disabled = true;
                        manualStatus.hidden = false;
                        manualStatus.classList.remove('videocore-gesture-chart-status--error');
                        manualStatus.textContent = cfg.i18n.manualBusy || 'Calculando…';

                        var request = new FormData();
                        request.append('action', 'videocore_automate_manual_valleys');
                        request.append('nonce', cfg.adminNonce || '');
                        request.append('result_key', btn.getAttribute('data-result-key'));
                        if (d.has_manual) {
                            request.append('force', '1');
                        }

                        fetch(cfg.ajaxUrl, { method: 'POST', body: request, credentials: 'same-origin' })
                            .then(function (response) {
                                return response.json();
                            })
                            .then(function (payload) {
                                if (!payload.success) {
                                    throw new Error((payload.data && payload.data.message) || 'Error');
                                }
                                d.has_manual = true;
                                d.chart = payload.data.chart || {};
                                d.notes = payload.data.notes || [];
                                d.smooth_tag = payload.data.smooth_tag || '';
                                paintNotes(notes, d.notes, d.smooth_tag);
                                renderChart(chartBox, d.chart);
                                manualBtn.textContent = cfg.i18n.manualAgain || 'Volver a calcular el método manual';
                                manualStatus.hidden = true;
                            })
                            .catch(function (error) {
                                manualStatus.hidden = false;
                                manualStatus.classList.add('videocore-gesture-chart-status--error');
                                manualStatus.textContent = error.message;
                            })
                            .finally(function () {
                                manualBtn.disabled = false;
                            });
                    });

                    var segments = d.segments || [];
                    var segTitle = document.createElement('h4');
                    segTitle.textContent = cfg.i18n.segmentsTitle || 'Segmentos de video';
                    detail.appendChild(segTitle);

                    if (!segments.length) {
                        var empty = document.createElement('p');
                        empty.textContent = cfg.i18n.noSegments || 'Sin segmentos.';
                        detail.appendChild(empty);
                    } else {
                        var player = buildSegmentPlayer(segments);
                        detail.appendChild(player.wrap);

                        var ul = document.createElement('ul');
                        ul.className = 'videocore-automate-segments';
                        segments.forEach(function (seg, idx) {
                            var li = document.createElement('li');
                            var playLink = document.createElement('a');
                            playLink.href = '#';
                            playLink.textContent = seg.name;
                            playLink.setAttribute(
                                'data-play-url',
                                normalizeMediaUrl(seg.play_url || seg.url),
                            );
                            if (idx === 0) {
                                playLink.classList.add('is-active');
                            }
                            playLink.addEventListener('click', function (ev) {
                                ev.preventDefault();
                                ul.querySelectorAll('a.is-active').forEach(function (a) {
                                    a.classList.remove('is-active');
                                });
                                playLink.classList.add('is-active');
                                loadVideoPlayer(
                                    player.video,
                                    seg.play_url || seg.url,
                                    player.now,
                                    seg.name,
                                );
                            });
                            li.appendChild(playLink);

                            var dl = document.createElement('a');
                            dl.className = 'videocore-automate-segment-dl';
                            dl.href = seg.url;
                            dl.textContent = cfg.i18n.downloadSegment || 'Descargar';
                            dl.setAttribute('download', '');
                            li.appendChild(document.createTextNode(' '));
                            li.appendChild(dl);

                            ul.appendChild(li);
                        });
                        detail.appendChild(ul);
                    }

                    if (d.trimmed_url) {
                        var trimP = document.createElement('p');
                        trimP.innerHTML =
                            '<a href="' +
                            d.trimmed_url +
                            '">' +
                            (cfg.i18n.trimmedVideo || 'Video recortado') +
                            '</a>';
                        detail.appendChild(trimP);
                    }
                })
                .catch(function (err) {
                    detail.innerHTML = '<p class="videocore-gesture-chart-status--error">' + err.message + '</p>';
                });
        });
    }

    function boot() {
        initTabs();
        initBatch();
        initResults();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
