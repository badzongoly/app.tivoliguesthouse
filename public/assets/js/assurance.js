(() => {
    const report = document.querySelector('.assurance');
    if (!report) return;
    const evidence = report.querySelector('.ra-evidence');
    let wasOpen = false;
    window.addEventListener('beforeprint', () => {
        if (evidence) {
            wasOpen = evidence.open;
            evidence.open = true;
        }
    });
    window.addEventListener('afterprint', () => {
        if (evidence) evidence.open = wasOpen;
    });
    report.querySelector('.ra-print').addEventListener('click', () => window.print());
})();
