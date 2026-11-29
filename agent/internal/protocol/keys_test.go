package protocol

import (
	"strings"
	"testing"
)

func TestParseOperationKeys(t *testing.T) {
	hexKey := strings.Repeat("ab", 32)

	keys, err := ParseOperationKeys([]byte("1:" + hexKey + "\n2:" + strings.Repeat("cd", 32) + "\n"))
	if err != nil || len(keys) != 2 || len(keys[1]) != 32 {
		t.Fatalf("got %v, %v", keys, err)
	}

	for name, content := range map[string]string{
		"empty":            "",
		"blank line":       "\n",
		"id zero":          "0:" + hexKey,
		"id too high":      "65536:" + hexKey,
		"leading zero":     "01:" + hexKey,
		"upper-case hex":   "1:" + strings.ToUpper(hexKey),
		"short key":        "1:" + hexKey[2:],
		"duplicate id":     "1:" + hexKey + "\n1:" + hexKey,
		"five keys":        strings.Repeat("1:"+hexKey+"\n", 5),
		"space":            "1: " + hexKey,
		"carriage return":  "1:" + hexKey + "\r",
		"trailing garbage": "1:" + hexKey + "\nfoo",
	} {
		t.Run(name, func(t *testing.T) {
			if _, err := ParseOperationKeys([]byte(content)); err == nil {
				t.Fatal("parsed")
			}
		})
	}
}
