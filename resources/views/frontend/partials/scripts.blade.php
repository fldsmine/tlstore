<script>
    (function () {
        var header = document.getElementById('siteHeader');
        if (header) {
            var onScroll = function () {
                header.classList.toggle('is-stuck', window.scrollY > 12);
            };
            onScroll();
            window.addEventListener('scroll', onScroll, { passive: true });
        }

        var menuBtn = document.getElementById('menuBtn');
        var mobileMenu = document.getElementById('mobileMenu');
        if (menuBtn && mobileMenu) {
            var setMenu = function (open) {
                mobileMenu.classList.toggle('open', open);
                menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            };
            menuBtn.addEventListener('click', function () {
                setMenu(!mobileMenu.classList.contains('open'));
            });
            mobileMenu.addEventListener('click', function (event) {
                if (event.target.closest('a')) { setMenu(false); }
            });
            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') { setMenu(false); }
            });
        }

        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var reveals = document.querySelectorAll('.reveal');
        if (reduce || !('IntersectionObserver' in window)) {
            for (var i = 0; i < reveals.length; i++) { reveals[i].classList.add('in'); }
        } else {
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        entry.target.classList.add('in');
                        observer.unobserve(entry.target);
                    }
                });
            }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
            for (var j = 0; j < reveals.length; j++) { observer.observe(reveals[j]); }
        }

        // Table of contents (legal pages): highlight the section in view.
        var tocLinks = document.querySelectorAll('[data-toc-link]');
        if (tocLinks.length && 'IntersectionObserver' in window) {
            var map = {};
            for (var t = 0; t < tocLinks.length; t++) {
                var id = tocLinks[t].getAttribute('href');
                if (id && id.charAt(0) === '#') { map[id.slice(1)] = tocLinks[t]; }
            }
            var sections = Object.keys(map).map(function (key) { return document.getElementById(key); }).filter(Boolean);
            var spy = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) { return; }
                    for (var key in map) { map[key].removeAttribute('aria-current'); }
                    if (map[entry.target.id]) { map[entry.target.id].setAttribute('aria-current', 'true'); }
                });
            }, { rootMargin: '-96px 0px -65% 0px', threshold: 0 });
            for (var s = 0; s < sections.length; s++) { spy.observe(sections[s]); }
        }

    })();
</script>
