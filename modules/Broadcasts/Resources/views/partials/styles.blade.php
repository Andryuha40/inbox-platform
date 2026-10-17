<style>
    .bc-wrap { padding: 18px 20px 40px; max-width: 1100px; }
    .bc-head { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 14px; }
    .bc-head h1 { font-size: 22px; margin: 0; color: #2a3b47; }
    .bc-tabs { display: flex; gap: 4px; margin-left: 8px; }
    .bc-tabs a { padding: 5px 12px; border-radius: 16px; color: #4d5d6a; }
    .bc-tabs a.active { background: #dfe8f1; color: #2f5586; font-weight: 600; }
    .bc-tabs a:hover { text-decoration: none; background: #eef2f5; }
    .bc-spacer { flex: 1; }
    .bc-card { background: #fff; border: 1px solid #e3e8eb; border-radius: 8px; padding: 16px 18px; margin-bottom: 14px; }
    .bc-card h3 { font-size: 15px; font-weight: 600; margin: 0 0 10px; color: #2a3b47; }
    .bc-muted { color: #8a96a0; font-size: 12px; }
    .bc-table { width: 100%; }
    .bc-table th { font-size: 12px; color: #72808e; font-weight: 600; padding: 6px 8px; border-bottom: 1px solid #e3e8eb; text-align: left; }
    .bc-table td { padding: 8px; border-bottom: 1px solid #f0f3f5; vertical-align: top; }
    .bc-pill { display: inline-block; padding: 1px 8px; border-radius: 10px; font-size: 12px; background: #eef2f5; color: #4d5d6a; }
    .bc-pill.running { background: #dfe8f1; color: #2f5586; }
    .bc-pill.done { background: #e2f1e6; color: #2d6a3e; }
    .bc-pill.paused { background: #fff3d6; color: #8a6d1f; }
    .bc-pill.bad { background: #fbe3e2; color: #a33a36; }
    .bc-bar { height: 6px; background: #eef2f5; border-radius: 3px; overflow: hidden; margin-top: 4px; min-width: 120px; }
    .bc-bar span { display: block; height: 100%; background: var(--brand-accent, #3f6ea8); }
    .bc-stats { display: flex; gap: 22px; flex-wrap: wrap; }
    .bc-stat b { font-size: 22px; display: block; color: #2a3b47; font-weight: 600; }
    .bc-note { background: #f5f8fb; border-left: 3px solid var(--brand-accent, #3f6ea8); padding: 10px 14px; border-radius: 4px; font-size: 13px; color: #4d5d6a; margin-bottom: 14px; }
    .bc-actions { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
    .bc-actions form { display: inline; margin: 0; }
    .bc-empty { text-align: center; padding: 40px 10px; color: #8a96a0; }
    .bc-code { font-family: Menlo, Consolas, monospace; font-size: 12px; background: #eef2f5; padding: 1px 5px; border-radius: 3px; }
    @media (max-width: 767px) {
        .bc-wrap { padding: 12px 10px 30px; }
        .bc-table .bc-hide-sm { display: none; }
    }
</style>
