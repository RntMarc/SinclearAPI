package game

// RNG ist ein leichtgewichtiger Xorshift64*-Generator.
// Deterministisch aus einem Seed und ohne math/rand-Overhead im WASM-Binary.
type RNG struct {
	state uint64
}

func NewRNG(seed int64) *RNG {
	s := uint64(seed)
	if s == 0 {
		s = 0x9e3779b97f4a7c15
	}
	return &RNG{state: s}
}

func NewRNG64(seed uint64) *RNG {
	if seed == 0 {
		seed = 0x9e3779b97f4a7c15
	}
	return &RNG{state: seed}
}

func (r *RNG) Uint64() uint64 {
	x := r.state
	x ^= x >> 12
	x ^= x << 25
	x ^= x >> 27
	r.state = x
	return x * 0x2545F4914F6CDD1D
}

func (r *RNG) Float64() float64 {
	return float64(r.Uint64()>>11) / (1 << 53)
}

func (r *RNG) Intn(n int) int {
	if n <= 1 {
		return 0
	}
	return int(r.Uint64() % uint64(n))
}
