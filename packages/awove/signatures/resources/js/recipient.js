// No analytics, network dependencies or biometric timing. All changes require normal CSRF-protected POSTs.
const invitationForm = document.querySelector("[data-invitation-form]");
if (invitationForm) {
    let bearer = location.hash.slice(1);
    history.replaceState(null, "", location.pathname);
    window.addEventListener("pagehide", () => {
        bearer = "";
    });
    invitationForm.addEventListener("submit", (event) => {
        if (!/^[a-f0-9]{64}$/.test(bearer)) {
            event.preventDefault();
            document.querySelector("[data-link-error]").hidden = false;
        } else {
            document.querySelector("[data-invitation-token]").value = bearer;
        }
    });
}
document.querySelectorAll("[data-signature-canvas]").forEach((canvas) => {
    const key = canvas.dataset.signatureCanvas;
    const text = document.querySelector(`[data-signature-text="${key}"]`);
    const hidden = document.querySelector(`[data-signature-points="${key}"]`);
    const context = canvas.getContext("2d");
    let strokes = [];
    let points = [];
    let drawing = false;
    const required = text.required;
    const clear = () => {
        points = [];
        strokes = [];
        hidden.value = "";
        context.clearRect(0, 0, canvas.width, canvas.height);
        text.required = required;
    };
    text.addEventListener("input", clear);
    window.addEventListener("pagehide", clear);
    document
        .querySelector(`[data-signature-clear="${key}"]`)
        .addEventListener("click", clear);
    canvas.addEventListener("pointerdown", (event) => {
        if (
            strokes.length >= 30 ||
            strokes.reduce((n, s) => n + s.length, 0) >= 1998
        )
            return;
        drawing = true;
        canvas.setPointerCapture(event.pointerId);
        context.lineWidth =
            (1.2 * canvas.width) / Number(canvas.dataset.signatureWidth);
        const box = canvas.getBoundingClientRect();
        points = [
            [
                Math.max(
                    0,
                    Math.min(1, (event.clientX - box.left) / box.width),
                ),
                Math.max(
                    0,
                    Math.min(1, (event.clientY - box.top) / box.height),
                ),
            ],
        ];
        context.beginPath();
        context.moveTo(
            points[0][0] * canvas.width,
            points[0][1] * canvas.height,
        );
        context.lineCap = "round";
    });
    canvas.addEventListener("pointermove", (event) => {
        if (
            !drawing ||
            points.length + strokes.reduce((n, s) => n + s.length, 0) >= 2000
        )
            return;
        const box = canvas.getBoundingClientRect();
        const x = Math.max(
            0,
            Math.min(1, (event.clientX - box.left) / box.width),
        );
        const y = Math.max(
            0,
            Math.min(1, (event.clientY - box.top) / box.height),
        );
        points.push([Number(x.toFixed(5)), Number(y.toFixed(5))]);
        if (points.length === 1)
            context.moveTo(x * canvas.width, y * canvas.height);
        context.lineTo(x * canvas.width, y * canvas.height);
        context.stroke();
    });
    const finish = () => {
        if (!drawing) return;
        drawing = false;
        if (points.length === 1) {
            points.push([...points[0]]);
            context.lineTo(
                points[0][0] * canvas.width,
                points[0][1] * canvas.height,
            );
            context.stroke();
        }
        if (points.length > 1) {
            strokes.push(points);
            hidden.value = JSON.stringify({ strokes });
            text.value = "";
            text.required = false;
        }
        points = [];
    };
    canvas.addEventListener("pointerup", finish);
    canvas.addEventListener("pointercancel", finish);
});
document.querySelector('[role="alert"]')?.focus();

// Back/forward cache must not restore a signed document or previously entered private values.
window.addEventListener("pagehide", () => {
    document
        .querySelectorAll(
            'input[name="token"], input[name="code"], input[name="consent"], input[name^="values["], input[name^="drawings["], textarea[name^="values["], textarea[name="reason"]',
        )
        .forEach((input) => {
            if (input.type === "checkbox") input.checked = false;
            else input.value = "";
        });
});
window.addEventListener("pageshow", (event) => {
    if (event.persisted) location.reload();
});
