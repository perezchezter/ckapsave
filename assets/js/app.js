// assets/js/app.js
// Vanilla JS DOM helpers and Fetch API integration for C-KapSave

document.addEventListener('DOMContentLoaded', () => {
    const memberSelect = document.getElementById('loanMemberSelect');
    const previewBox = document.getElementById('memberEligibilityPreview');

    if (memberSelect && previewBox) {
        memberSelect.addEventListener('change', async () => {
            const memberId = memberSelect.value;
            if (!memberId) {
                previewBox.innerHTML = '<span class="text-muted">Select a member above to preview live savings balance and 3x loan eligibility.</span>';
                return;
            }

            previewBox.innerHTML = '<span class="text-muted">Checking member ledger...</span>';

            try {
                const res = await fetch(`api/fetch_ledger.php?action=member_standing&member_id=${encodeURIComponent(memberId)}`);
                const data = await res.json();

                if (data.status === 'success' && data.member) {
                    const m = data.member;
                    const badge = m.eligible
                         ? '<span class="badge bg-success">Eligible (Active)</span>'
                         : `<span class="badge bg-danger">Ineligible (${m.membership_status})</span>`;

                    previewBox.innerHTML = `
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <div>
                                <strong>${m.full_name}</strong> ${badge}<br>
                                <small class="text-muted">
                                    Total Balance: &#8369;${m.total_balance} |
                                    Held Collateral: &#8369;${m.total_held} |
                                    Available: <strong>&#8369;${m.available_savings}</strong>
                                </small>
                            </div>
                            <div class="text-end">
                                <small class="text-muted d-block">Max 3x Loanable</small>
                                <span class="fw-bold text-primary">&#8369;${m.max_loanable}</span>
                            </div>
                        </div>
                    `;
                } else {
                    previewBox.innerHTML = `<span class="text-danger">${data.message || 'Unable to load member data.'}</span>`;
                }
            } catch (err) {
                previewBox.innerHTML = `<span class="text-danger">Fetch failed: ${err.message}</span>`;
            }
        });
    }

    const logSearchInput = document.getElementById('liveLogSearch');
    const logTableBody = document.getElementById('auditLogsBody');

    if (logSearchInput && logTableBody) {
        let debounceTimer;
        logSearchInput.addEventListener('input', () => {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(async () => {
                const q = logSearchInput.value.trim();
                try {
                    const res = await fetch(`api/fetch_ledger.php?action=search_logs&q=${encodeURIComponent(q)}`);
                    const data = await res.json();
                    if (data.status === 'success') {
                        if (data.logs.length === 0) {
                            logTableBody.innerHTML = '<tr><td colspan="6" class="text-center text-muted">No matching transaction logs found.</td></tr>';
                            return;
                        }
                        logTableBody.innerHTML = data.logs.map(log => {
                            const statusBadge = log.status === 'Rejected'
                                ? '<span class="badge bg-danger">Rejected</span>'
                                : '<span class="badge bg-success">Completed</span>';
                            return `
                                <tr>
                                    <td>#${log.transaction_id}</td>
                                    <td>${log.transaction_type}</td>
                                    <td>${log.member_name}</td>
                                    <td>&#8369;${Number(log.amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</td>
                                    <td>${statusBadge}</td>
                                    <td><small>${log.remarks || ''}</small></td>
                                </tr>
                            `;
                        }).join('');
                    }
                } catch (err) {
                    console.error('Log search error:', err);
                }
            }, 250);
        });
    }
});