// 自動運用のダッシュボード（docs/06 §7）：運用ごとの評価額・最高値・市場平均（運用額を市場平均で伸ばした値）を Chart.js で描く

import {
    CategoryScale, Chart, Legend, LinearScale, LineController, LineElement, PointElement, Tooltip,
} from 'chart.js';

Chart.register(CategoryScale, LinearScale, LineController, LineElement, PointElement, Tooltip, Legend);

const yen = new Intl.NumberFormat('ja-JP');

document.querySelectorAll('[data-trading-chart]').forEach((canvas) => {
    const days = JSON.parse(canvas.dataset.tradingChart);
    new Chart(canvas, {
        type: 'line',
        data: {
            labels: days.map((d) => d.date),
            datasets: [
                { label: '評価額', data: days.map((d) => d.value), borderColor: '#1d4ed8', borderWidth: 2, pointRadius: 0 },
                { label: '最高値', data: days.map((d) => d.peak), borderColor: '#94a3b8', borderWidth: 1, borderDash: [2, 2], pointRadius: 0 },
                { label: '市場平均', data: days.map((d) => d.market), borderColor: '#f59e0b', borderWidth: 1.5, borderDash: [4, 3], pointRadius: 0 },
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
