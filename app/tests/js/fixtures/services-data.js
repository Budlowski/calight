// Repräsentative Antwort von GET /api/billings/order/{id}/services für den Praxisfall AU202612001
// (Testdaten): drei Aufmaße mit anerkannten Mehrmengen in 1.03 und 2.01, zusätzlich Rapport RP202612002.
// Formate wie vom Server: Mengen mit drei, Preise mit vier, Beträge mit zwei Nachkommastellen.
const POSITIONS = {
  "1.01": ["Baustelleneinrichtung und Einmessen", "1.000", "psch", "375.0000", "Vorarbeiten und Schlitze"],
  "1.02": ["Installationsschlitze im Mauerwerk", "100.000", "m", "9.6500", "Vorarbeiten und Schlitze"],
  "1.03": ["Unterputzdosen bohren und setzen", "54.000", "Stk", "16.8200", "Vorarbeiten und Schlitze"],
  "1.04": ["Schutzrohr für Bodenstrecken", "80.000", "m", "5.9300", "Vorarbeiten und Schlitze"],
  "2.01": ["NYM-J 3×1,5 mm²", "300.000", "m", "3.2900", "Leitungen"],
  "2.02": ["NYM-J 5×1,5 mm²", "60.000", "m", "3.8800", "Leitungen"],
  "2.03": ["NYM-J 3×2,5 mm²", "140.000", "m", "3.8800", "Leitungen"],
  "2.04": ["NYM-J 5×2,5 mm²", "20.000", "m", "4.9200", "Leitungen"],
  "2.05": ["Leitungen kennzeichnen und Rohinstallation dokumentieren", "1.000", "psch", "352.0000", "Leitungen"],
};
// [Aufmaß, Position, Menge, davon innerhalb der Vertragsmenge]
const CONTRIBUTIONS = [
  ["m1", "1.01", "1.000", "1.000"], ["m1", "1.02", "50.000", "50.000"], ["m1", "1.03", "30.000", "30.000"], ["m1", "1.04", "20.000", "20.000"],
  ["m1", "2.01", "350.000", "300.000"], ["m1", "2.05", "1.000", "1.000"],
  ["m2", "1.02", "50.000", "50.000"], ["m2", "1.03", "42.000", "24.000"], ["m2", "2.02", "60.000", "60.000"], ["m2", "2.03", "140.000", "140.000"],
  ["m3", "1.04", "60.000", "60.000"], ["m3", "2.04", "20.000", "20.000"],
];
const MEASUREMENTS = [
  ["m1", "AM202612001", "2026-12-10", 1, "2984.20"], ["m2", "AM202612002", "2026-12-17", 2, "1964.94"], ["m3", "AM202612003", "2026-12-20", 3, "454.20"],
];

export function practiceData() {
  const key = (number) => `order:o1:${number}`;
  const segments = CONTRIBUTIONS.map(([root, number, quantity, within]) => ({
    id: `${root}|${key(number)}|${key(number)}#contract`, rootId: root, key: key(number), pot: `${key(number)}#contract`, reason: null,
    quantity, available: quantity, withinQuantity: within, withinAvailable: within, reserved: "0.000", billed: "0.000", inDraft: "0.000",
    unitPrice: POSITIONS[number][3],
  }));
  return {
    order: { id: "o1", number: "AU202612001", type: "offer", customerName: "Testkunde" },
    measurements: MEASUREMENTS.map(([id, number, date, sequence, total]) => ({
      id, number, title: "Teilaufmaß", date, serviceFrom: date, serviceTo: date, sequence, netTotal: total, billableValue: total,
      billedValue: "0.00", reservedValue: "0.00", availableValue: total, unclarifiedValue: "0.00", billingState: "not_billed",
      billingStateLabel: "Nicht abgerechnet", hints: [], hasAvailable: true,
    })),
    pots: Object.entries(POSITIONS).map(([number, [, , , price]]) => ({
      id: `${key(number)}#contract`, key: key(number), decisionId: null, unitPrice: price, label: "Vertragspreis", byContract: false,
      discountable: false, sourceKey: "order:o1", capacity: "0.000", reserved: "0.000", billed: "0.000", waived: "0.000",
      available: "0.000", consumedQuantity: "0.000", consumedAmount: "0.00", inDraft: "0.000",
    })),
    segments,
    positions: Object.entries(POSITIONS).map(([number, [text, agreed, unit, , title]]) => ({
      key: key(number), number, shortText: text, unit, agreedQuantity: agreed, sourceKey: "order:o1", sourceLabel: "Auftrag",
      titles: [title], remainingQuantity: "0.000", unclarifiedQuantity: "0.000", unclarifiedValue: "0.00", pots: [`${key(number)}#contract`],
    })),
    sources: [],
    drafts: [],
    summary: { invoicedNetTotal: "0.00", preparedNetTotal: "0.00" },
    totals: { availableValue: "5403.34" },
    workReports: {
      reports: [{
        id: "r2", number: "RP202612002", title: "Zusätzliche Schalterdosen", workDate: "2026-12-21", workDateTo: null, status: "processed",
        selectable: true, superseded: false, billingStatus: "open", billingStatusLabel: "Offen", evaluatedAmount: "350.00", billedAmount: "0.00",
        reservedAmount: "0.00", availableAmount: "350.00",
        items: [
          { id: "i1", description: "Arbeitszeit Monteur", availableQuantity: "5.000", availableAmount: "300.00", unit: "h", unitPrice: "60.0000" },
          { id: "i2", description: "Schalterdosen", availableQuantity: "10.000", availableAmount: "50.00", unit: "Stk", unitPrice: "5.0000" },
        ],
      }],
      totals: { availableAmount: "350.00" },
    },
    permissions: { create: true, decide: true },
  };
}
