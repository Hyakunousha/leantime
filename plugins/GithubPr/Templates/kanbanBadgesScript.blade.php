@if (! empty($badgesByTicket))
<script>
(function () {
    var badges = @json($badgesByTicket);
    var toneStyles = {
        merged: 'background:#f3e8ff;color:#6d28d9;border:1px solid #d8b4fe;',
        approved: 'background:#dcfce7;color:#15803d;border:1px solid #86efac;',
        open: 'background:#dbeafe;color:#1d4ed8;border:1px solid #93c5fd;',
        draft: 'background:#f3f4f6;color:#4b5563;border:1px solid #d1d5db;',
        warning: 'background:#fee2e2;color:#b91c1c;border:1px solid #fca5a5;',
        closed: 'background:#f3f4f6;color:#6b7280;border:1px solid #d1d5db;'
    };

    function createPillElement(pill) {
        var el = document.createElement(pill.url ? 'a' : 'span');
        if (pill.url) {
            el.href = pill.url;
            el.target = '_blank';
            el.rel = 'noopener noreferrer';
            el.addEventListener('click', function (e) { e.stopPropagation(); });
        }
        el.textContent = pill.label;
        if (pill.title) {
            el.title = pill.title;
        }
        el.style.cssText = 'display:inline-block;font-size:11px;font-weight:600;line-height:1.3;padding:2px 7px;border-radius:10px;text-decoration:none;' + (toneStyles[pill.tone] || toneStyles.open);
        return el;
    }

    function injectKanbanPrBadges() {
        Object.keys(badges).forEach(function (ticketId) {
            var card = document.getElementById('ticket_' + ticketId);
            if (!card || card.querySelector('.githubpr-kanban-badge')) {
                return;
            }
            var meta = badges[ticketId];
            if (!meta || !meta.label) {
                return;
            }

            var wrap = document.createElement('div');
            wrap.className = 'githubpr-kanban-badge';
            wrap.style.cssText = 'margin:4px 0 6px 0;display:flex;flex-wrap:wrap;gap:4px;';

            var items = Array.isArray(meta.pills) && meta.pills.length > 0
                ? meta.pills
                : [{ label: meta.label, tone: meta.tone, url: meta.url, title: meta.title }];

            items.forEach(function (pill) {
                if (pill && pill.label) {
                    wrap.appendChild(createPillElement(pill));
                }
            });

            var content = card.querySelector('.kanbanCardContent');
            if (content && content.parentNode) {
                content.parentNode.insertBefore(wrap, content.nextSibling);
            } else {
                card.appendChild(wrap);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', injectKanbanPrBadges);
    } else {
        injectKanbanPrBadges();
    }
})();
</script>
@endif
