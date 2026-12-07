// ダッシュボード（株価データ管理）の操作とポーリング（docs/01 §8）。
// サーバーが返す「状況」（FetchStatusSummary::current() と同じ形）を受け取り、画面を書き換える。

const POLL_INTERVAL_MS = 3000;

const root = document.querySelector('[data-dashboard]');

if (root) {
    const startButton = document.getElementById('start-button');
    const cancelButton = document.getElementById('cancel-button');
    const cancelModal = document.getElementById('cancel-modal');
    const messageBox = document.getElementById('dashboard-message');
    const pollError = document.getElementById('poll-error');
    const numberFormat = new Intl.NumberFormat('ja-JP');

    let current = JSON.parse(document.getElementById('dashboard-status').textContent);
    let pollTimer = null;
    let sending = false; // 開始・中止の送信中（連打防止）

    // 'run.processed_days' のような名前で、状況の中の値を取り出す
    const valueAt = (status, path) => path.split('.').reduce((obj, key) => (obj == null ? null : obj[key]), status);

    const toggle = (id, visible) => document.getElementById(id).classList.toggle('hidden', !visible);

    function showMessage(text) {
        messageBox.textContent = text ?? '';
        messageBox.classList.toggle('hidden', !text);
    }

    // 状況に合わせて画面全体を書き換える
    function render(status) {
        current = status;
        const run = status.run;
        const running = run?.is_running ?? false;

        root.querySelectorAll('[data-field]').forEach((el) => {
            const value = valueAt(status, el.dataset.field);
            if (value == null || value === '') {
                el.textContent = '-';
            } else {
                el.textContent = el.dataset.format === 'number' ? numberFormat.format(value) : value;
            }
        });

        const badge = document.getElementById('run-status-badge');
        badge.dataset.status = run?.status ?? 'none';
        badge.textContent = run?.status_label ?? '未実行';

        startButton.disabled = sending || !status.api_key_configured || status.busy_reason !== null;
        document.getElementById('busy-reason').textContent = status.busy_reason ?? '';
        toggle('busy-reason', status.busy_reason !== null && !running);
        toggle('retry-hint', status.counts.failed > 0 && !running);
        toggle('range-estimated', status.range.estimated);

        toggle('progress-section', running);
        if (running) {
            const percent = run.target_days > 0 ? Math.round((run.processed_days / run.target_days) * 100) : 0;
            document.getElementById('progress-bar').style.width = `${percent}%`;
            toggle('retry-message', !!run.retry_message);
            toggle('cancel-requested', run.cancel_requested);
            cancelButton.disabled = sending || run.cancel_requested;
        }

        toggle('result-section', run !== null);
        toggle('run-error', !!run?.error_message);
        renderFailedDates(status.failed_dates);

        // 取得中ならポーリングを続け、終わったら止める
        if (running) {
            schedulePoll();
        } else {
            stopPolling();
        }
    }

    function renderFailedDates(failedDates) {
        const body = document.getElementById('failed-dates-body');
        body.replaceChildren(
            ...failedDates.map(({ date, error_message: error }) => {
                const tr = document.createElement('tr');
                for (const [text, className] of [[date, 'py-2 pr-4 whitespace-nowrap'], [error, 'py-2']]) {
                    const td = document.createElement('td');
                    td.className = className;
                    td.textContent = text ?? ''; // textContent なので、エラー文に記号が入っても HTML として解釈されない
                    tr.appendChild(td);
                }
                return tr;
            }),
        );
        toggle('failed-dates', failedDates.length > 0);
    }

    // サーバーへリクエストを送り、{ status, message } を受け取る
    async function request(url, method = 'GET') {
        const response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                // POST には CSRF トークンが必要。共通レイアウトの <meta name="csrf-token"> から読む
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
        });

        let body = null;
        try {
            body = await response.json();
        } catch {
            // JSON でない応答（セッション切れの 419 など）
        }

        if (response.status === 419) {
            return { status: null, message: '画面の有効期限が切れました。ページを再読み込みしてください' };
        }
        if (!body?.status) {
            throw new Error(`unexpected response: ${response.status}`);
        }

        return { status: body.status, message: response.ok ? null : body.message };
    }

    function schedulePoll() {
        if (pollTimer === null) {
            pollTimer = setTimeout(poll, POLL_INTERVAL_MS);
        }
    }

    function stopPolling() {
        clearTimeout(pollTimer);
        pollTimer = null;
    }

    async function poll() {
        pollTimer = null;
        try {
            const { status } = await request(root.dataset.statusUrl);
            pollError.classList.add('hidden');
            if (status) {
                render(status);
            }
        } catch {
            // Docker の一時停止などで届かなくても、あきらめずに続ける
            pollError.classList.remove('hidden');
            schedulePoll();
        }
    }

    // 開始・中止の共通処理：ボタンを止めて送信し、返ってきた状況で画面を戻す
    async function send(url) {
        sending = true;
        startButton.disabled = true;
        cancelButton.disabled = true;
        showMessage(null);

        try {
            const { status, message } = await request(url, 'POST');
            showMessage(message);
            sending = false;
            render(status ?? current);
        } catch {
            sending = false;
            showMessage('サーバーに接続できませんでした。時間をおいて再度お試しください');
            render(current);
        }
    }

    startButton.addEventListener('click', () => send(root.dataset.startUrl));

    cancelButton.addEventListener('click', () => {
        cancelModal.returnValue = '';
        cancelModal.showModal();
    });

    // モーダルが閉じたとき、「中止する」が押されていれば中止を送る
    cancelModal.addEventListener('close', () => {
        if (cancelModal.returnValue === 'confirm') {
            send(root.dataset.cancelUrl);
        }
    });

    render(current);
}

// ---- 事前計算の欄：「すべて計算し直す」と、計算中の進み具合（5 秒ごと） ----
const metricsBox = document.querySelector('[data-metrics]');
if (metricsBox) {
    const text = metricsBox.querySelector('[data-metrics-text]');
    const button = metricsBox.querySelector('[data-metrics-build]');
    const nf = new Intl.NumberFormat('ja-JP');
    let timer = null;

    const show = (s, message = null) => {
        button.disabled = s.running;
        const error = metricsBox.querySelector('[data-metrics-error]');
        if (error) error.textContent = s.running ? '' : s.failed_message ?? '';
        if (message) {
            text.textContent = message;
        } else if (s.running) {
            text.textContent = `計算中…（${nf.format(s.processed)}／${nf.format(s.total)} 銘柄）`;
        } else if (s.last_completed_at) {
            text.textContent = `最後に計算した日時：${s.last_completed_at}（${nf.format(s.row_count)} 行）`;
        }
        if (s.running && timer === null) {
            timer = setInterval(poll, 5000);
        } else if (!s.running && timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    };
    const poll = async () => show(await (await fetch(metricsBox.dataset.statusUrl, { headers: { Accept: 'application/json' } })).json());

    button.addEventListener('click', async () => {
        button.disabled = true;
        const response = await fetch(metricsBox.dataset.buildUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
        });
        const body = await response.json();
        show(body, response.ok ? null : body.message);
    });
    poll();
}
