/**
 * Schneeeffekt (Canvas). Wird nur geladen, wenn der Admin-Schalter aktiv ist und das Datum im Zeitraum liegt.
 * - ca. 60 Flocken, Canvas am Ende des body, ueber den Inhalten (pointer-events: none, Klicks werden nicht blockiert)
 * - pausiert, wenn der Tab nicht sichtbar ist
 * - startet nicht, wenn das Betriebssystem "weniger Bewegung" meldet (prefers-reduced-motion)
 * - kein Cookie, kein Tracking, keine Daten
 */
(function () {
    'use strict';

    var FLAKE_COUNT = 60;

    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
    }
    if (!window.requestAnimationFrame || !document.createElement('canvas').getContext) {
        return;
    }

    var canvas = document.createElement('canvas');
    canvas.id = 'snow-effect-canvas';
    canvas.setAttribute('aria-hidden', 'true');
    canvas.style.cssText = 'position:fixed;top:0;left:0;width:100%;height:100%;pointer-events:none;z-index:1000;';
    var ctx = canvas.getContext('2d');
    if (!ctx) {
        return;
    }
    document.body.appendChild(canvas);
    document.body.classList.add('snow-effect-active');

    var width = 0;
    var height = 0;
    var flakes = [];
    var frameId = null;
    var lastTime = 0;

    function resize() {
        var ratio = window.devicePixelRatio || 1;
        width = window.innerWidth;
        height = window.innerHeight;
        canvas.width = Math.round(width * ratio);
        canvas.height = Math.round(height * ratio);
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
    }

    function createFlake(randomY) {
        return {
            x: Math.random() * width,
            y: randomY ? Math.random() * height : -Math.random() * 40,
            radius: 1 + Math.random() * 3,
            speed: 25 + Math.random() * 45,
            drift: 8 + Math.random() * 14,
            phase: Math.random() * Math.PI * 2,
            alpha: 0.5 + Math.random() * 0.5
        };
    }

    function init() {
        flakes = [];
        for (var i = 0; i < FLAKE_COUNT; i++) {
            flakes.push(createFlake(true));
        }
    }

    function draw(time) {
        var dt = lastTime ? Math.min((time - lastTime) / 1000, 0.1) : 0;
        lastTime = time;

        ctx.clearRect(0, 0, width, height);
        ctx.fillStyle = '#ffffff';
        for (var i = 0; i < flakes.length; i++) {
            var f = flakes[i];
            f.phase += dt;
            f.y += f.speed * dt;
            f.x += Math.sin(f.phase) * f.drift * dt;
            if (f.y - f.radius > height) {
                flakes[i] = createFlake(false);
                continue;
            }
            ctx.globalAlpha = f.alpha;
            ctx.beginPath();
            ctx.arc(f.x, f.y, f.radius, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.globalAlpha = 1;
        frameId = window.requestAnimationFrame(draw);
    }

    function start() {
        if (frameId !== null || document.hidden) {
            return;
        }
        lastTime = 0;
        frameId = window.requestAnimationFrame(draw);
    }

    function stop() {
        if (frameId !== null) {
            window.cancelAnimationFrame(frameId);
            frameId = null;
        }
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            stop();
        } else {
            start();
        }
    });

    var resizeTimer = null;
    window.addEventListener('resize', function () {
        window.clearTimeout(resizeTimer);
        resizeTimer = window.setTimeout(resize, 150);
    });

    resize();
    init();
    start();
})();
