/**
 * Gemeinsamer Abrechnen-Bereich für Kellner-App (index.html) und Kassa (kassa.html):
 * Schritt 1 „Kunde zahlt“ (inkl. Trinkgeld), Schritt 2 „Gast gibt Bargeld“ (Scheine/Münzen zählen),
 * darunter Rückgeld bzw. „Fehlt noch“.
 *
 * Verwendung:
 *   const cashCalc = useCashCalc({ ref, computed, watch, reactive }, amountToPayRef, vibrate);
 *   app.component('cash-calc-panel', CashCalcPanel);
 *   <cash-calc-panel :calc="cashCalc" :show-cash="true" :format-price="formatPrice"></cash-calc-panel>
 */

export const parseMoneyInput = (val) => {
  if (typeof val === 'number') return isFinite(val) ? Math.round(val * 100) / 100 : 0;
  if (!val) return 0;
  const num = parseFloat(String(val).trim().replace(',', '.'));
  return isFinite(num) ? Math.round(num * 100) / 100 : 0;
};

const moneyRaw = (v) => (v > 0 ? (Math.round(v * 100) / 100).toFixed(2).replace('.', ',') : '0,00');

/** Runde Zahlbeträge knapp über dem offenen Betrag (für „Kunde zahlt … inkl. Trinkgeld“). */
export const getCashSuggestions = (amount) => {
  const a = Math.round((Number(amount) || 0) * 100) / 100;
  if (a <= 0) return [];
  const maxTip = Math.max(a * 1.25, a + 5);
  const tipTarget = Math.round(a * 110) / 100;
  const set = {};
  const add = (v) => {
    v = Math.round(v * 100) / 100;
    if (v > a && v <= maxTip) set[v.toFixed(2)] = v;
  };
  [1, 5, 10, 20, 50].forEach((step) => {
    add(Math.ceil(a / step) * step);
    add(Math.ceil(tipTarget / step) * step);
  });
  return Object.keys(set).map(k => set[k]).sort((x, y) => x - y).slice(0, 5);
};

export const CASH_NOTES = [5, 10, 20, 50, 100, 200];
export const CASH_COINS = [2, 1, 0.5, 0.2, 0.1];
export const cashPieceLabel = (v) => (v >= 1 ? `${v} €` : `${Math.round(v * 100)} ct`);

export function useCashCalc({ ref, computed, watch, reactive }, amountToPay, vibrate = () => {}) {
  const calcWishRaw = ref('0,00');
  const calcGivenRaw = ref('0,00');
  // Jeder Tipp auf Schein/Münze landet als Cent-Wert in cashTallyLog (Reihenfolge für „Zurück“).
  // cashGivenMode: 'exact' = passend (folgt dem Zahlbetrag), 'tally' = gezählt, 'manual' = eingetippt
  const cashTallyLog = ref([]);
  const cashGivenMode = ref('exact');

  const due = () => Number(amountToPay.value) || 0;
  const calcWish = computed(() => parseMoneyInput(calcWishRaw.value));
  const calcGiven = computed(() => parseMoneyInput(calcGivenRaw.value));
  const calcTip = computed(() => Math.max(0, Math.round((calcWish.value - due()) * 100) / 100));
  const calcChange = computed(() => {
    const wish = calcWish.value || due();
    return Math.max(0, Math.round((calcGiven.value - wish) * 100) / 100);
  });
  const cashSuggestions = computed(() => getCashSuggestions(due()));
  const isWishTooLow = computed(() => due() > 0 && calcWish.value < (due() - 0.005));
  const isGivenTooLow = computed(() => {
    const wish = calcWish.value || due();
    return wish > 0 && calcGiven.value > 0 && calcGiven.value < (wish - 0.005);
  });
  const missingAmount = computed(() => Math.max(0, Math.round(((calcWish.value || due()) - calcGiven.value) * 100) / 100));

  const tallyCounts = computed(() => {
    const m = {};
    cashTallyLog.value.forEach(c => { m[c] = (m[c] || 0) + 1; });
    return m;
  });
  const cashCount = (v) => tallyCounts.value[Math.round(v * 100)] || 0;
  const cashTallyText = computed(() => Object.keys(tallyCounts.value)
    .map(Number).sort((a, b) => b - a)
    .map(c => `${tallyCounts.value[c]}× ${cashPieceLabel(c / 100)}`)
    .join(' + '));
  const setGivenCents = (cents) => { calcGivenRaw.value = moneyRaw(cents / 100); };

  const resetTally = () => {
    cashTallyLog.value = [];
    cashGivenMode.value = 'exact';
  };
  /** Dialog/Bon neu: Zahlbetrag und Bargeld = offener Betrag, Zählung leer. */
  const reset = (amount) => {
    const v = Number(amount) || 0;
    calcWishRaw.value = moneyRaw(v);
    calcGivenRaw.value = moneyRaw(v);
    resetTally();
  };
  const setCalcWish = (val) => {
    calcWishRaw.value = moneyRaw(Number(val) || 0);
    vibrate(20);
  };
  const setCalcGivenExact = () => {
    resetTally();
    calcGivenRaw.value = moneyRaw(calcWish.value || due());
    vibrate(20);
  };
  const addCashPiece = (v) => {
    if (cashGivenMode.value !== 'tally') cashTallyLog.value = [];
    cashGivenMode.value = 'tally';
    cashTallyLog.value = [...cashTallyLog.value, Math.round(v * 100)];
    setGivenCents(cashTallyLog.value.reduce((a, b) => a + b, 0));
    vibrate(20);
  };
  const undoCashPiece = () => {
    if (cashTallyLog.value.length <= 1) { setCalcGivenExact(); return; }
    cashTallyLog.value = cashTallyLog.value.slice(0, -1);
    setGivenCents(cashTallyLog.value.reduce((a, b) => a + b, 0));
    vibrate(20);
  };
  const onCalcGivenInput = () => {
    cashTallyLog.value = [];
    cashGivenMode.value = 'manual';
  };

  // Zahlbetrag ändert sich (Trinkgeld): „passend“ folgt, gezählte Scheine bleiben (dann zeigt „Fehlt noch“ die Lücke)
  watch(calcWish, (newWish) => {
    if (cashGivenMode.value === 'tally') return;
    if (cashGivenMode.value === 'exact' || calcGiven.value < newWish) {
      calcGivenRaw.value = moneyRaw(newWish);
    }
  });

  return reactive({
    calcWishRaw, calcGivenRaw, calcWish, calcGiven, calcTip, calcChange,
    cashSuggestions, isWishTooLow, isGivenTooLow, missingAmount,
    cashTallyLog, cashGivenMode, cashTallyText,
    cashNotes: CASH_NOTES, cashCoins: CASH_COINS, cashPieceLabel, cashCount,
    reset, setCalcWish, setCalcGivenExact, addCashPiece, undoCashPiece, onCalcGivenInput,
    amountToPay,
  });
}

export const CashCalcPanel = {
  name: 'CashCalcPanel',
  props: {
    calc: { type: Object, required: true },
    showCash: { type: Boolean, default: true },
    formatPrice: { type: Function, required: true },
    idPrefix: { type: String, default: 'calc' },
  },
  methods: {
    short(v) { return this.formatPrice(v).replace(/^€\s*/, ''); },
  },
  template: `
    <section class="ff-calc-step">
      <div class="ff-calc-step-header">
        <span class="ff-calc-step-num">1</span>
        <label class="ff-calc-step-title" :for="idPrefix + '-wish-input'">
          Kunde zahlt
          <span v-if="calc.calcTip > 0" class="tip-badge">+ {{ formatPrice(calc.calcTip) }} Trinkgeld</span>
          <span v-else class="ff-calc-step-hint">inkl. Trinkgeld</span>
        </label>
        <input
          :id="idPrefix + '-wish-input'"
          type="text"
          inputmode="decimal"
          v-model="calc.calcWishRaw"
          class="text-input calc-inline-input"
          :class="{ 'input-highlight': calc.calcTip > 0, 'input-warn': calc.isWishTooLow }">
      </div>
      <div class="calc-quick-bills calc-quick-row">
        <button type="button" class="bill-btn" :class="{ active: Math.abs(calc.calcWish - calc.amountToPay) < 0.005 }" @click="calc.setCalcWish(calc.amountToPay)">Passend</button>
        <button
          v-for="sug in calc.cashSuggestions.slice(0, 4)"
          :key="sug"
          type="button"
          class="bill-btn"
          :class="{ active: Math.abs(calc.calcWish - sug) < 0.005 }"
          @click="calc.setCalcWish(sug)">{{ short(sug) }}</button>
      </div>
      <div v-if="calc.isWishTooLow" class="cash-missing">⚠ Weniger als offen ({{ formatPrice(calc.amountToPay) }})</div>
    </section>

    <section v-if="showCash" class="ff-calc-step">
      <div class="ff-calc-step-header">
        <span class="ff-calc-step-num">2</span>
        <label class="ff-calc-step-title" :for="idPrefix + '-given-input'">
          Gast gibt Bargeld
          <span class="ff-calc-step-hint">antippen oder eintippen</span>
        </label>
        <input
          :id="idPrefix + '-given-input'"
          type="text"
          inputmode="decimal"
          v-model="calc.calcGivenRaw"
          @input="calc.onCalcGivenInput"
          class="text-input calc-inline-input"
          :class="{ 'input-warn': calc.isGivenTooLow }">
      </div>
      <div class="cash-notes" role="group" aria-label="Scheine antippen zum Zählen">
        <button
          v-for="n in calc.cashNotes"
          :key="n"
          type="button"
          class="cash-note"
          :class="['cash-note-' + n, { counted: calc.cashCount(n) > 0 }]"
          :aria-label="n + '-Euro-Schein' + (calc.cashCount(n) ? ', ' + calc.cashCount(n) + ' gezählt' : '')"
          @click="calc.addCashPiece(n)">
          <span class="cash-note-val">{{ n }} €</span>
          <span v-if="calc.cashCount(n)" class="cash-count" aria-hidden="true">{{ calc.cashCount(n) }}×</span>
        </button>
      </div>
      <div class="cash-coins" role="group" aria-label="Münzen antippen zum Zählen">
        <button
          v-for="c in calc.cashCoins"
          :key="c"
          type="button"
          class="cash-coin"
          :class="{ counted: calc.cashCount(c) > 0 }"
          :aria-label="calc.cashPieceLabel(c) + '-Münze' + (calc.cashCount(c) ? ', ' + calc.cashCount(c) + ' gezählt' : '')"
          @click="calc.addCashPiece(c)">
          {{ calc.cashPieceLabel(c) }}
          <span v-if="calc.cashCount(c)" class="cash-count" aria-hidden="true">{{ calc.cashCount(c) }}×</span>
        </button>
      </div>
      <div class="cash-tally-bar">
        <div class="cash-tally-text" aria-live="polite">
          <span v-if="calc.cashGivenMode === 'tally'" class="cash-tally-list">{{ calc.cashTallyText }}</span>
          <template v-else-if="calc.cashGivenMode === 'exact'">Passend gegeben</template>
          <template v-else>Betrag eingetippt</template>
        </div>
        <div class="cash-tally-actions">
          <button v-if="calc.cashGivenMode === 'tally'" type="button" class="bill-btn cash-exact-btn" @click="calc.undoCashPiece">↶ Zurück</button>
          <button type="button" class="bill-btn cash-exact-btn" :class="{ active: calc.cashGivenMode === 'exact' }" @click="calc.setCalcGivenExact">Passend</button>
        </div>
      </div>
    </section>

    <div v-if="showCash" class="calc-change-box" :class="{ 'is-missing': calc.isGivenTooLow }" aria-live="polite">
      <template v-if="calc.isGivenTooLow">
        <span class="calc-label">Fehlt noch</span>
        <span class="calc-change-val">{{ formatPrice(calc.missingAmount) }}</span>
      </template>
      <template v-else>
        <span class="calc-label">Rückgeld</span>
        <span class="calc-change-val">{{ formatPrice(calc.calcChange) }}</span>
      </template>
    </div>
  `,
};
