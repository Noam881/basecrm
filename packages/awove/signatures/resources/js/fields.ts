import type { FieldType, SignatureField } from "./types";
export const minimumFieldWidth = 0.02;
export const minimumFieldHeight = 0.01;
export function finite(value: number, fallback: number): number {
    return Number.isFinite(value) ? value : fallback;
}
export function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, finite(value, min)));
}
export function placement(field: SignatureField): SignatureField {
    const width = clamp(field.width, minimumFieldWidth, 1);
    const height = clamp(field.height, minimumFieldHeight, 1);
    return {
        ...field,
        width,
        height,
        x: clamp(field.x, 0, 1 - width),
        y: clamp(field.y, 0, 1 - height),
        font_size: Math.round(clamp(field.font_size, 8, 32)),
    };
}
export function moveField(
    field: SignatureField,
    dx: number,
    dy: number,
): SignatureField {
    return placement({
        ...field,
        x: field.x + finite(dx, 0),
        y: field.y + finite(dy, 0),
    });
}
export function newField(
    type: FieldType,
    key: string,
    page: number,
    x: number,
    y: number,
    role: string | null,
    label: string,
): SignatureField {
    const sizes: Record<FieldType, [number, number]> = {
        text: [0.3, 0.05],
        multiline: [0.4, 0.14],
        date: [0.22, 0.05],
        checkbox: [0.04, 0.04],
        signature: [0.3, 0.08],
        initials: [0.14, 0.065],
    };
    const [width, height] = sizes[type];
    const recipient = type === "signature" || type === "initials";
    return placement({
        key,
        label,
        type,
        page,
        x,
        y,
        width,
        height,
        required: true,
        source: recipient ? "recipient" : "sender",
        role: recipient ? role : null,
        font_size: recipient ? 20 : 11,
    });
}
export function fieldProblems(
    fields: SignatureField[],
    roles: string[],
    pageNumbers: number[],
): string[] {
    const issues: string[] = [];
    const keys = new Set<string>();
    if (fields.length > 80)
        issues.push("A document can contain up to 80 fields.");
    for (const field of fields) {
        if (!/^[a-z][a-z0-9_]{0,59}$/.test(field.key) || keys.has(field.key))
            issues.push(
                "Field keys must be unique and use letters, numbers and underscores.",
            );
        keys.add(field.key);
        if (!field.label.trim() || field.label.length > 120)
            issues.push("Every field needs a label of up to 120 characters.");
        if (!pageNumbers.includes(field.page))
            issues.push(
                "Every field must be placed on an available document page.",
            );
        if (
            field.source === "recipient" &&
            (!field.role || !roles.includes(field.role))
        )
            issues.push("Assign every recipient field to an available role.");
        if (
            ["signature", "initials"].includes(field.type) &&
            field.source !== "recipient"
        )
            issues.push(
                "Signatures and initials must be completed by a recipient.",
            );
        if (
            !Number.isInteger(field.font_size) ||
            field.font_size < 8 ||
            field.font_size > 32
        )
            issues.push("Choose a whole-number font size from 8 to 32 points.");
        if (
            ![
                field.x,
                field.y,
                field.width,
                field.height,
                field.font_size,
            ].every(Number.isFinite) ||
            field.x < 0 ||
            field.y < 0 ||
            field.width < minimumFieldWidth ||
            field.height < minimumFieldHeight ||
            field.x + field.width > 1.000001 ||
            field.y + field.height > 1.000001
        )
            issues.push("Keep every field inside its document page.");
    }
    return [...new Set(issues)];
}
