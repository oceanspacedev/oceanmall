/// <reference types="node" />
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { PASSWORD_HINT, PASSWORD_RULES_STRING, passwordMeetsRules } from '@/lib/password-rules';

test('customers can use eight characters without a required mix', () => {
  for (const password of ['abcdefgh', '12345678', 'ABCDEFGH', '!@#$%^&*', 'dua kata', 'abcdefg😀']) {
    assert.equal(passwordMeetsRules(password), true);
  }
});

test('blank and short passwords fail, including seven characters with an emoji', () => {
  for (const password of ['', '        ', 'abcdefg', 'abcdef😀']) {
    assert.equal(passwordMeetsRules(password), false);
  }
});

test('the checklist and iOS suggest the customer minimum', () => {
  assert.equal(PASSWORD_HINT, 'Minimal 8 karakter');
  assert.equal(PASSWORD_RULES_STRING, 'minlength: 8;');
});
