/** Fecha local como «2026-12-11» (la que usan los filtros y los campos de fecha). */
export const fechaIso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
