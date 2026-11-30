// Package badge verifies Ticketat badge QR codes offline.
//
// A badge payload is "TK1.{reference}.{eventId}.{signature}", where the signature is an
// Ed25519 signature (base64url) of "TK1.{reference}.{eventId}" made by the Laravel API.
// Only the public key is needed here: this service can check badges but never create them.
// The format is shared with the API through contracts/badges-v1.json (ADR 0004, ADR 0006).
package badge

import (
	"crypto/ed25519"
	"encoding/base64"
	"errors"
	"fmt"
	"strconv"
	"strings"
)

const version = "TK1"

// ErrInvalid means the payload is not a valid, untampered badge. It deliberately does not
// say why: a scanner only needs "refused", and details would help someone forging badges.
var ErrInvalid = errors.New("badge: invalid")

// Badge is what a valid QR code proves: this registration, for this event.
type Badge struct {
	Reference string
	EventID   int64
}

// Verifier checks badge signatures with the API's public key.
type Verifier struct {
	key ed25519.PublicKey
}

// NewVerifier takes the public key as the API publishes it (standard base64, 32 bytes).
func NewVerifier(publicKey string) (*Verifier, error) {
	key, err := base64.StdEncoding.DecodeString(strings.TrimSpace(publicKey))
	if err != nil || len(key) != ed25519.PublicKeySize {
		return nil, fmt.Errorf("badge: public key must be %d bytes in base64", ed25519.PublicKeySize)
	}

	return &Verifier{key: ed25519.PublicKey(key)}, nil
}

// Verify returns the badge in payload, or ErrInvalid. It accepts exactly what the API's
// BadgeSigner accepts (surrounding spaces, base64 padding), checked by the shared contract.
//
// Steps: check the shape (4 parts, version, numeric event id), rebuild the signed message
// from the reference and event id, and let ed25519.Verify check the 64-byte signature
// against it with the public key. Changing any character breaks the check.
func (v *Verifier) Verify(payload string) (Badge, error) {
	parts := strings.Split(strings.TrimSpace(payload), ".")
	if len(parts) != 4 || parts[0] != version || !isDigits(parts[2]) {
		return Badge{}, ErrInvalid
	}

	eventID, err := strconv.ParseInt(parts[2], 10, 64)
	if err != nil {
		return Badge{}, ErrInvalid
	}

	signature, ok := decodeSignature(parts[3])
	if !ok || !ed25519.Verify(v.key, message(parts[1], eventID), signature) {
		return Badge{}, ErrInvalid
	}

	return Badge{Reference: parts[1], EventID: eventID}, nil
}

// message is what the API signs. The event id is written as a number, like PHP's (int) cast.
func message(reference string, eventID int64) []byte {
	return []byte(version + "." + reference + "." + strconv.FormatInt(eventID, 10))
}

// decodeSignature reads base64url with or without padding, like the API's decoder. The
// replacer also accepts standard base64 ("+", "/"), as PHP's decoder does after its strtr.
func decodeSignature(text string) ([]byte, bool) {
	raw := strings.TrimRight(strings.NewReplacer("+", "-", "/", "_").Replace(text), "=")
	signature, err := base64.RawURLEncoding.DecodeString(raw)
	if err != nil || len(signature) != ed25519.SignatureSize {
		return nil, false
	}

	return signature, true
}

func isDigits(s string) bool {
	if s == "" {
		return false
	}
	for _, r := range s {
		if r < '0' || r > '9' {
			return false
		}
	}

	return true
}
