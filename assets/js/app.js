document.addEventListener('DOMContentLoaded', function () {
    const sidebar = document.getElementById('appSidebar');
    const backdrop = document.getElementById('sidebarBackdrop');
    const toggleBtn = document.getElementById('sidebarToggleBtn');
    const closeBtn = document.getElementById('sidebarCloseBtn');

    function openSidebar() {
        if (sidebar) sidebar.classList.add('show');
        if (backdrop) backdrop.classList.add('show');
    }

    function closeSidebar() {
        if (sidebar) sidebar.classList.remove('show');
        if (backdrop) backdrop.classList.remove('show');
    }

    if (toggleBtn) toggleBtn.addEventListener('click', openSidebar);
    if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
    if (backdrop) backdrop.addEventListener('click', closeSidebar);

    // Highlight active section on sidebar click for in-page anchors
    document.querySelectorAll('.sidebar-link').forEach(link => {
        link.addEventListener('click', function () {
            if (window.innerWidth < 992) {
                closeSidebar();
            }
        });
    });

    // AJAX Mark All Notifications Read
    const markAllBtn = document.getElementById('markAllReadBtn');
    if (markAllBtn) {
        markAllBtn.addEventListener('click', async function () {
            const baseUrl = document.body.dataset.baseUrl || '';
            const csrfToken = document.body.dataset.csrfToken || '';

            try {
                const res = await fetch(baseUrl + '/auth/notifications_read.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded',
                        'X-CSRF-Token': csrfToken
                    },
                    body: 'csrf_token=' + encodeURIComponent(csrfToken)
                });
                const data = await res.json();
                if (data && data.ok) {
                    const badge = document.getElementById('notifBadge');
                    if (badge) badge.remove();
                    markAllBtn.remove();
                    document.querySelectorAll('#notifList .list-group-item').forEach(item => {
                        item.classList.remove('bg-primary-subtle', 'bg-opacity-25');
                        const newPill = item.querySelector('.badge.bg-primary');
                        if (newPill) newPill.remove();
                    });
                }
            } catch (err) {
                console.error('Failed to mark notifications read:', err);
            }
        });
    }
});
