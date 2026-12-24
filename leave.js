const startDay = document.querySelector('[name=start]');
const endDay = document.querySelector('[name=end]');
const period = document.querySelector('[name=period]');
const isHalf = () => period && period.value !== '3';
function syncDates() {
  endDay.min = startDay.value || startDay.min;
  if (isHalf() || endDay.value < startDay.value) endDay.value = startDay.value;
}
startDay?.addEventListener('change', syncDates);
document.querySelectorAll('[data-date]').forEach(day => {
  day.onclick = () => {
    startDay.value = endDay.value = day.dataset.date;
    syncDates();
    (isHalf() ? reason : endDay).focus();
  };
});
const count = document.querySelector('#count');
function previewDays() {
  count.textContent = '';
  if (!startDay.value || !endDay.value || !startDay.validity.valid || !endDay.validity.valid) return;
  const holidays = new Set(JSON.parse(count.dataset.holidays));
  let days = 0;
  for (let t = startDay.valueAsNumber; t <= endDay.valueAsNumber; t += 86400000) {
    const day = new Date(t);
    if (day.getUTCDay() && !holidays.has(day.toISOString().slice(0, 10))) days++;
  }
  if (days && isHalf()) days = 0.5;
  count.textContent = days ? days + (days <= 1 ? ' working day' : ' working days') : 'Select at least one working day.';
}
function updatePeriod() {
  endDay.disabled = isHalf();
  endDay.closest('label').style.display = isHalf() ? 'none' : '';
  document.querySelector('#start-label').textContent = isHalf() ? 'Leave date' : 'First day';
  syncDates();
  previewDays();
}
period?.addEventListener('change', updatePeriod);
if (period) window.addEventListener('pageshow', updatePeriod);
startDay?.addEventListener('change', previewDays);
endDay?.addEventListener('change', previewDays);
document.querySelectorAll('[data-date]').forEach(day => day.addEventListener('click', previewDays));
const reason = document.querySelector('textarea[name="reason"]');
reason?.addEventListener('input', () => {
  reason.setCustomValidity(/[^\p{Z}\p{C}]/u.test(reason.value) ? '' : 'Enter a reason for leave.');
});
