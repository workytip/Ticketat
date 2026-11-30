// Package gatepass verifies gate passes: what lets a gate member or a scanner device
// check people in to one event (ADR 0007). The API issues them as EdDSA JWTs (RFC 8037);
// this service checks them offline with the API's public key, so the door does not ask
// the API who is allowed to scan.
//
// The format is pinned by contracts/gate-passes-v1.json, tested here and in the API.
package gatepass

import (
	"bytes"
	"crypto/ed25519"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"strings"
	"time"
)

const (
	issuer   = "ticketat-api"
	audience = "ticketat-checkin"
)

// ErrInvalid covers every pass that must not be accepted: malformed, forged, expired,
// or meant for something else. Callers do not need to know which.
var ErrInvalid = errors.New("invalid gate pass")

// Pass is a verified gate pass: who scans, for which event, until when.
type Pass struct {
	ScannerType    string // "member" or "device"
	ScannerID      string // user id, or the device's OAuth client id
	ScannerName    string
	OrganizationID int64
	EventID        int64
	ExpiresAt      time.Time
}

// Verifier checks passes with the API's public key.
type Verifier struct {
	publicKey ed25519.PublicKey
}

// NewVerifier takes the public key as base64 (GATE_PASS_PUBLIC_KEY).
func NewVerifier(publicKeyBase64 string) (*Verifier, error) {
	key, err := base64.StdEncoding.DecodeString(strings.TrimSpace(publicKeyBase64))
	if err != nil || len(key) != ed25519.PublicKeySize {
		return nil, errors.New("the gate pass public key must be 32 bytes, base64")
	}

	return &Verifier{publicKey: ed25519.PublicKey(key)}, nil
}

// Verify returns the pass when the token is authentic and valid at now.
func (v *Verifier) Verify(token string, now time.Time) (Pass, error) {
	parts := strings.Split(token, ".")
	if len(parts) != 3 {
		return Pass{}, ErrInvalid
	}

	// The algorithm is fixed, never taken from the token: "none" or "HS256" are refused
	// before the signature is even looked at
	var header struct {
		Alg string `json:"alg"`
	}
	if err := decodePart(parts[0], &header); err != nil || header.Alg != "EdDSA" {
		return Pass{}, ErrInvalid
	}
	signature, err := base64.RawURLEncoding.DecodeString(parts[2])
	if err != nil || !ed25519.Verify(v.publicKey, []byte(parts[0]+"."+parts[1]), signature) {
		return Pass{}, ErrInvalid
	}

	var claims struct {
		Iss   string `json:"iss"`
		Aud   string `json:"aud"`
		Sub   string `json:"sub"`
		Name  string `json:"name"`
		Org   int64  `json:"org"`
		Event int64  `json:"event"`
		Exp   int64  `json:"exp"`
	}
	if err := decodePart(parts[1], &claims); err != nil {
		return Pass{}, ErrInvalid
	}
	scannerType, scannerID, ok := strings.Cut(claims.Sub, ":")
	switch {
	case claims.Iss != issuer, claims.Aud != audience,
		!ok || scannerID == "" || (scannerType != "member" && scannerType != "device"),
		claims.Name == "", claims.Org <= 0, claims.Event <= 0,
		!now.Before(time.Unix(claims.Exp, 0)):
		return Pass{}, ErrInvalid
	}

	return Pass{
		ScannerType:    scannerType,
		ScannerID:      scannerID,
		ScannerName:    claims.Name,
		OrganizationID: claims.Org,
		EventID:        claims.Event,
		ExpiresAt:      time.Unix(claims.Exp, 0).UTC(),
	}, nil
}

func decodePart(part string, into any) error {
	data, err := base64.RawURLEncoding.DecodeString(part)
	if err != nil {
		return err
	}
	decoder := json.NewDecoder(bytes.NewReader(data))
	if err := decoder.Decode(into); err != nil {
		return fmt.Errorf("decoding: %w", err)
	}

	return nil
}
