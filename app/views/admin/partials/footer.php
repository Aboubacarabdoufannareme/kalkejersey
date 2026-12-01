            </main>

            <!-- FOOTER -->
            <footer class="site-footer admin-footer">
                <div class="footer-content">
                    <p class="copyright">
                        &copy; <?= date('Y') ?> KalkeJersey Admin. All rights reserved.
                    </p>
                </div>
            </footer>

        </div><!-- /.admin-main -->
    </div><!-- /.admin-layout -->

    <script>
    (function () {
        var layout = document.getElementById('admin-layout');
        var sidebar = document.getElementById('admin-sidebar');
        var overlay = document.getElementById('admin-overlay');
        var toggle = document.getElementById('nav-toggle');
        var collapseBtn = document.getElementById('sidebar-collapse');
        var mobileQuery = window.matchMedia('(max-width: 1023px)');

        function isMobile() { return mobileQuery.matches; }

        function openDrawer() {
            sidebar.classList.add('open');
            overlay.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            toggle.setAttribute('aria-label', 'Close navigation menu');
            document.body.classList.add('admin-drawer-open');
            var firstLink = sidebar.querySelector('.sidebar-link');
            if (firstLink) { firstLink.focus(); }
        }

        function closeDrawer() {
            sidebar.classList.remove('open');
            overlay.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
            toggle.setAttribute('aria-label', 'Open navigation menu');
            document.body.classList.remove('admin-drawer-open');
            toggle.focus();
        }

        function drawerOpen() { return sidebar.classList.contains('open'); }

        toggle.addEventListener('click', function () {
            if (drawerOpen()) { closeDrawer(); } else { openDrawer(); }
        });

        overlay.addEventListener('click', closeDrawer);

        // Close the drawer after a navigation selection (mobile only).
        sidebar.addEventListener('click', function (e) {
            if (e.target.closest('a') && isMobile()) { closeDrawer(); }
        });

        // Escape closes the drawer and returns focus to the toggle.
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && drawerOpen()) { closeDrawer(); }
        });

        // If the viewport grows past the breakpoint, reset drawer state.
        if (mobileQuery.addEventListener) {
            mobileQuery.addEventListener('change', function () {
                if (!isMobile() && drawerOpen()) {
                    sidebar.classList.remove('open');
                    overlay.hidden = true;
                    document.body.classList.remove('admin-drawer-open');
                }
            });
        }

        // Desktop collapse: icon-only sidebar, labels remain in tooltips.
        collapseBtn.addEventListener('click', function () {
            var collapsed = layout.classList.toggle('admin-layout--collapsed');
            collapseBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            collapseBtn.title = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
        });
    })();
    </script>

</body>

</html>
