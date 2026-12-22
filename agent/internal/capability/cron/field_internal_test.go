package cron

import "testing"

// Audit A-61 (2026-12-17): "+5" passed validation and cron then ignored the whole file.
func TestCronFieldsTakeDigitsOnly(t *testing.T) {
	for _, field := range []string{"+5", "-1", "1-+3", "*/+2", " 5", "5 ", "0x5"} {
		if validateCronField(field, 0, 59) {
			t.Errorf("%q was accepted", field)
		}
	}

	for _, field := range []string{"5", "05", "1-3", "*/2", "1,2,3", "1-10/2", "*"} {
		if !validateCronField(field, 0, 59) {
			t.Errorf("%q was refused", field)
		}
	}
}
