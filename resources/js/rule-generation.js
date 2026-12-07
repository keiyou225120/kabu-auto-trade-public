// ルール生成の結果（docs/04 §20）
//  - 実行中は進み具合を 3 秒ごとに取りに行き、終わったら画面を読み直す
//  - つないだ運用の資産の推移（3N 位より下を売る・何もしない・市場平均）を Chart.js で描く

import {
    CategoryScale, Chart, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip,
} from 'chart.js';

Chart.register(CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend);

const POLL_INTERVAL_MS = 3000;
const progress = document.querySelector('[data-progress]');

if (progress) {
    const message = progress.querySelector('[data-progress-message]');
    const bar = progress.querySelector('[data-progress-bar]');
    const poll = async () => {
        try {
            const response = await fetch(progress.dataset.statusUrl, { headers: { Accept: 'application/json' } });
            const status = await response.json();
            if (!status.is_active) {
                window.location.reload();
                return;
            }
            message.textContent = status.message ?? '始めるのを待っています';
            bar.style.width = `${status.total ? Math.round((status.current / status.total) * 100) : 0}%`;
        } catch {
            // 一時的に取れなくても、次の回にもう一度取りに行く
        }
        setTimeout(poll, POLL_INTERVAL_MS);
    };
    setTimeout(poll, POLL_INTERVAL_MS);
}

const yen = new Intl.NumberFormat('ja-JP');

document.querySelectorAll('[data-equity-chart]').forEach((canvas) => {
    const data = JSON.parse(canvas.dataset.equityChart);
    new Chart(canvas, {
        type: 'line',
        data: {
            labels: data.top.map((d) => d.date),
            datasets: [
                { label: '3N 位より下を売る', data: data.top.map((d) => d.equity), borderColor: '#1d4ed8', borderWidth: 2, pointRadius: 0 },
                { label: '何もしない', data: data.keep.map((d) => d.equity), borderColor: '#94a3b8', borderWidth: 1.5, pointRadius: 0 },
                { label: '市場平均', data: data.top.map((d) => d.market), borderColor: '#f59e0b', borderWidth: 1.5, borderDash: [4, 3], pointRadius: 0 },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: { y: { ticks: { callback: (v) => `${yen.format(Math.round(v / 10000))} 万円` } } },
            plugins: {
                tooltip: { callbacks: { label: (item) => `${item.dataset.label}：${yen.format(item.parsed.y)} 円` } },
            },
        },
    });
});
