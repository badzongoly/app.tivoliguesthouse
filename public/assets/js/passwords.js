'use strict';
document.querySelectorAll('[data-password-toggle]').forEach(button => {
  const input = document.getElementById(button.dataset.passwordToggle);
  if (!input) return;
  const subject = (button.getAttribute('aria-label') || 'Show password').replace(/^Show /, '');
  button.setAttribute('aria-controls', input.id);
  button.addEventListener('click', () => {
    const visible = input.type === 'password';
    input.type = visible ? 'text' : 'password';
    button.textContent = visible ? 'Hide' : 'Show';
    button.setAttribute('aria-pressed', String(visible));
    button.setAttribute('aria-label', (visible ? 'Hide ' : 'Show ') + subject);
  });
});// Keep recovery tokens out of HTTP URLs, access logs and referrers.
const resetToken = document.getElementById('reset-token');
if (resetToken && window.location.hash) {
  resetToken.value = new URLSearchParams(window.location.hash.slice(1)).get('token') || '';
  history.replaceState(null, '', window.location.pathname);
}

// A local hint for new passwords. The server still validates every submission.
document.querySelectorAll('.auth-form #password-match').forEach(status => {
  const form = status.closest('form');
  const password = form.elements.namedItem('password');
  const confirmation = form.elements.namedItem('confirm_password');
  const update = () => {
    const message = !confirmation.value ? '' : password.value === confirmation.value
      ? 'Passwords match.' : 'Passwords do not match yet.';
    if (status.textContent !== message) status.textContent = message;
  };
  form.addEventListener('input', update);
  window.addEventListener('pageshow', update);
});
