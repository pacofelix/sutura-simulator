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

        if (window.videoCoreGestureRuns && window.videoCoreGestureRuns.i18n) {
            cfg.chartI18n = window.videoCoreGestureRuns.i18n;
        }

        var runs = payload.runs || [];
        var datasets = [];
        var COLORS = [
            { e: 'rgba(180,180,180,0.55)', smooth: '#2271b1', valley: '#d63638' },
        ];
        var pal = COLORS[0];
        var run = runs[0];
        if (!run) {
            return;
        }

        if (run.e && run.e.length) {
            datasets.push({
                label: (run.label || 'Run') + ' — E original',
                data: run.frames.map(function (f, i) {
                    return { x: f, y: run.e[i] };
                }),
                borderColor: pal.e,
                borderWidth: 1,
                pointRadius: 0,
                tension: 0.1,
            });
        }
        var smoothY = run.e_smooth && run.e_smooth.length ? run.e_smooth : run.e;
        datasets.push({
            label: (run.label || 'Run') + ' — E suavizada',
            data: run.frames.map(function (f, i) {
                return { x: f, y: smoothY[i] };
            }),
            borderColor: pal.smooth,
            borderWidth: 2.5,
            pointRadius: 0,
            tension: 0.15,
        });
        if (run.valleys && run.valleys.length) {
            datasets.push({
                label: (run.label || 'Run') + ' — valles válidos',
                data: run.valleys,
                type: 'scatter',
                borderColor: pal.valley,
                backgroundColor: pal.valley,
                pointRadius: 7,
            });
        }
        if (payload.threshold_e != null && run.frames.length) {
            datasets.push({
                label: 'Umbral E (' + payload.threshold_e + ')',
                data: [
                    { x: run.frames[0], y: payload.threshold_e },
                    { x: run.frames[run.frames.length - 1], y: payload.threshold_e },
                ],
                borderDash: [6, 4],
                borderWidth: 1,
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

                    if (d.smooth_tag) {
                        var tag = document.createElement('p');
                        tag.className = 'description';
                        tag.innerHTML = '<code>' + d.smooth_tag + '</code>';
                        detail.appendChild(tag);
                    }

                    var chartBox = document.createElement('div');
                    chartBox.className = 'videocore-gesture-chart-panel';
                    detail.appendChild(chartBox);
                    renderChart(chartBox, d.chart || {});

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
