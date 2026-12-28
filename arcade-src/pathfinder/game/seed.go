package game

import "encoding/binary"

// Freier Level-Seed aus (Größe, Levelnummer), stabil über Generatorversionen
// hinaus nur bei gleicher GeneratorVersion vergleichbar.
func FreeSeed(size, level int) uint64 {
	return mix64(uint64(GeneratorVersion), uint64(size), uint64(level), 0x46524545) // "FREE"
}

// DailyLevelSeed leitet den Seed eines Daily-Levels aus dem Tages-Seed ab.
func DailyLevelSeed(dailySeed uint64, index int) uint64 {
	return mix64(dailySeed, uint64(index), 0x4441494c59) // "DAILY"
}

// mix64 kombiniert Werte deterministisch zu einem 64-Bit-Seed (SplitMix64).
func mix64(parts ...uint64) uint64 {
	h := uint64(0x9e3779b97f4a7c15)
	for _, p := range parts {
		h = (h ^ (p + 0x9e3779b97f4a7c15 + (h << 6) + (h >> 2))) * 0xbf58476d1ce4e5b9
	}
	// Finalizer.
	h ^= h >> 33
	h *= 0xff51afd7ed558ccd
	h ^= h >> 33
	h *= 0xc4ceb9fe1a85ec53
	h ^= h >> 33
	return h
}

// SeedFromHex parst einen 16-stelligen Hex-String in ein uint64.
func SeedFromHex(s string) (uint64, bool) {
	if len(s) != 16 {
		return 0, false
	}
	var buf [8]byte
	for i := 0; i < 8; i++ {
		hi, ok1 := hexVal(s[2*i])
		lo, ok2 := hexVal(s[2*i+1])
		if !ok1 || !ok2 {
			return 0, false
		}
		buf[i] = hi<<4 | lo
	}
	return binary.BigEndian.Uint64(buf[:]), true
}

func hexVal(c byte) (byte, bool) {
	switch {
	case c >= '0' && c <= '9':
		return c - '0', true
	case c >= 'a' && c <= 'f':
		return c - 'a' + 10, true
	case c >= 'A' && c <= 'F':
		return c - 'A' + 10, true
	default:
		return 0, false
	}
}
