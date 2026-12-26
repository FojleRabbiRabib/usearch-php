# Changelog

All notable changes to `usearch-php` are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
Release tags carry the plain extension version (`v0.1.0`), prereleases append
`-rc.N`, and rehearsal tags use `vrehearsal.N`; each release pairs the version
with a vendored USearch pin, recorded in the tag message, `php_usearch.h`, and
the release notes. 0.1.0 vendored USearch 2.26.2.

## 0.3.0 - 2026-12-26

### Added
- Cross-language index-file interoperability gate: `tests/quality/interop.php` and its C++
  reference helper `tests/quality/interop_cpp.cpp` verify bidirectional binary serialization
  and search fidelity across 10 configurations (Cosine F32/F16/BF16/I8, L2sq F32, Ip F32,
  Hamming B1,
  Haversine F32, tombstones/deletions, empty index) and in-memory buffer variants
  (`saveBuffer`/`loadBuffer`/`viewBuffer`/`metadataBuffer`) against upstream USearch (C++ and Python).
- Benchmark regression ratchet: `tools/benchmark.php ratchet` measures a fixed deterministic
  suite (build/search at two shapes, F16- and I8-quantized search, `view()` and `load()` query
  paths) and gates it against the committed baseline `tests/quality/benchmark-baseline.json`,
  failing past per-metric bands (20% query latency, 25% build rate, 2% memory and footprint)
  and on host-class mismatches; `--record` re-baselines after deliberate improvements.
- Debian packages (`php<N>-usearch`) and RPM packages for both Remi layouts (`php-usearch`
  and `php<N>-php-usearch`), built from the same gated EL8 module and reproducible byte for
  byte, for PHP 8.3, 8.4 and 8.5; the release workflow builds them for x86_64 and arm64. The
  RPMs are signed in a separate job, and every release asset also gets a cosign bundle.
  `tools/test-deb.sh` and `tools/test-rpm.sh` install, upgrade, remove and reinstall a package in
  clean Debian, Ubuntu, EL and Fedora containers.

### Changed
- The C++ runtime (libstdc++ and libgcc) is linked into the module on ELF platforms where the
  static archives exist, so the module depends on the C library only and carries no
  `GLIBCXX`/`CXXABI` version floor; `tools/gate-linkage.sh` asserts it, and `MSHUTDOWN` releases
  the runtime's one-time exception pool so the memory gate stays leak-free. The linker shim
  addresses the archives with GROUP: on aarch64 the libgcc_eh unwinder references the
  outline-atomic helpers that libgcc.a defines, and an INPUT shim leaves that backward reference
  undefined — every link-time gate passes while the module fails to load with "undefined symbol:
  __aarch64_cas8_acq_rel" on EL8 arm64.
- Prebuilt glibc Linux binaries (PIE archives and bare `.so`) are built in an AlmaLinux 8 image
  (`tools/build-el8.sh`, glibc 2.28, digest-pinned base image, gcc-toolset 14 and Remi PHP)
  instead of on the CI runner, lowering the glibc floor from 2.34 to 2.28. The same build also
  runs the leak, recall and interop gates on the exact bytes that ship.
- Prebuilt glibc binaries are stripped of debug information once, in the EL8 build, before the
  gates run: the PIE zips and bare `.so` shrink, and crash backtraces from them show no symbol
  names.
- The release workflow accepts only `vX.Y.Z`, `vX.Y.Z-rc.N`, and `vrehearsal.N` tags (numbers
  without leading zeros), refuses a rehearsal tag once its release tag exists, refuses any
  tag its own checkout did not fetch, marks prerelease and rehearsal tags as
  prereleases, and creates the release as a draft that it publishes only after every asset is
  attached and checked; every asset name must survive GitHub's
  upload rewriting and match the shape the package repository admits, every action and image
  in the workflows is pinned by commit SHA or digest, and a lint fails the build on any
  floating reference.
- The benchmark drivers (`tools/benchmark.php`, `tools/benchmark-compare.php`) are tracked in
  the repository as development tooling; they remain outside the PECL package manifest.
- The installation and security guides document the signed apt/dnf package repository flows
  with the key fingerprint check, and how to verify every release artifact (SHA256SUMS,
  cosign bundle, rpm signature).
- The benchmark and parity measure children no longer construct the shared 20,000 x 128 view
  fixture during cleanup: cleanup unlinks only a fixture the process built, cutting a non-view
  measure run from 7.6 s to 1.3 s with byte-identical case metrics.
- The asset-name collision checker extracts names without GNU find `-printf`, so it runs on
  BSD find (macOS) like the repository's other developer tools; the listing stays
  byte-identical, including the case-insensitive collision detection.
- Vendored sources compile with `-fno-strict-aliasing`: NumKong's native `nk_f16_t` is `__fp16`
  on aarch64 and USearch's scalar wrappers reach it through a `std::uint16_t const*` pun that
  GCC 14 at `-O2` folds to a constant zero — every F16 `get()` returned all-zero coordinates on
  arm64 while search stayed correct. Our own translation units keep strict aliasing.
- The interop gate's C++ reference helper links with `-lpthread`: the vendored core's
  read-write locks resolve as weak references that fail to link on some pre-2.34 glibc
  toolchains, while newer glibc folds pthread into libc and masks the gap.
- The deb lifecycle test refuses to pass when its find-based leftover check cannot run: a
  missing directory now fails the check loudly instead of being read as "nothing left".
- The phpt runner matches a test's expectation against its whole output: unexpected lines before
  or after it used to pass, and a `/` in the expectation broke the match.
- The deb build's second assembly really runs under `umask 077`: the assembly function reset the
  umask itself, so the byte comparison could not catch a file mode left to the caller.

### Fixed
- Reject unsupported built-in metric kinds before they reach USearch; reserve kind `0` for custom
  callback serialization labels.
- Persist custom indexes with an explicit unknown metric marker. Loaded indexes require metric
  installation before comparisons, read-only views reject the marker, and failed restores leave the
  current index intact.
- Validate serialized vector dimensions and row width before restoring an index from a file or
  buffer.
- `Jaccard`, `Hamming`, `Tanimoto` and `Sorensen` require `Scalar::B1`: the constructor,
  `changeMetric()` and `exactSearch()` raise `ValueError` otherwise. Other storage formats were
  read as bit words and returned `NaN` or wrong distances.
- `distance()` uses an installed custom metric whatever kind label it carries, instead of the
  built-in the label names, and refuses to run from inside that callback on every storage format
  instead of answering `0` on quantized ones.
- Calling `__construct()` on a constructed index raises `Error` instead of replacing the index and
  leaking it.
- `Usearch\Index` is `final` at run time, as its stub already declared, so a subclass is refused.
- The `multi` option accepts only a boolean; the string `"false"` used to enable it.
- Calls into the native core now catch C++ exceptions and raise them as `Usearch\Exception`
  (`Native index failure: …`); the vendored core keeps its assertions enabled and they throw,
  which used to end the process. `Index::metadataBuffer('')` and a `reserve()` (or `add()` growth)
  the allocator cannot serve raise instead of aborting. Memory exhaustion while the key table
  reclaims removed entries can still end the process; `docs/security.md` says so.
- `load()`, `loadBuffer()`, `view()` and `viewBuffer()` check the serialized neighbour graph before
  the core uses it, and raise `Usearch\Exception` ("Index graph …") for sizes that disagree with the
  vectors, an invalid connectivity or entry point, a negative or mismatched node level, node records
  that overrun the input, an overlong neighbour list, or a neighbour that is not an existing node at
  that level. The same entrances now also refuse a `multi` flag that is not a bool, a built-in
  metric that has no implementation for the stored scalar kind (the first search used to call a null
  function) and a Haversine index narrower than two scalars. Random edits to a saved index used to
  crash the process in about two thirds of `load()` calls and four in ten `view()` calls. Opening a
  view now reads the graph once, which costs time proportional to the graph (about 7 ms more for a
  120 MB file with a warm page cache), and `load()` takes about 10% longer.
- `load()` and `loadBuffer()` raise "Out of memory!" where running out of memory used to end the
  process: a node that cannot be allocated is refused instead of being left null, and the key table is
  probed before the core builds it. Under `ulimit -v` with a 12.7 MB file the process still ends in a
  band of about 125 KB. `view()` is not protected and still ends the process in a band of about 2 MB.
  A header that declares zero dimensions is refused.
- `metadata()` and `metadataBuffer()` refuse a `multi` flag that is not a bool. They used to hand
  PHP the raw byte as a boolean, which could crash the process. They also refuse zero or
  out-of-range dimensions (a huge count came back negative), and `metadataBuffer()` now reports the
  same kinds as `metadata()` for a header written before USearch 2.10.
- `save()`, `load()`, `view()` and `metadata()` now apply `open_basedir`, which they ignored, so a
  script could read index files outside the allowed directories, and `save()` could create or
  overwrite any file the PHP user can write. With a restriction in force, relative paths are
  resolved against PHP's working directory, and a refused or unresolvable path raises
  `Usearch\Exception`.
- A `view()` that could not open its file closed file descriptor 0, which is standard input or a
  FastCGI socket, and whatever PHP opened next in its place on the following failure.
- `save()` reported success when the final write of the file failed (a full disk, a quota or a file
  size limit) and left a truncated index. It now raises `Usearch\Exception` with the system's reason;
  the incomplete file stays at the destination.
- The file behind a `view()` is opened close-on-exec, so processes a script starts no longer inherit
  its descriptor.
- A new damaged-file gate, `tests/quality/graph-fuzz.php`, restores fixed-seed mutants of a saved
  index, and every metric against every scalar kind, in child processes and fails if any is killed.
- A Haversine index created without `dimensions` stored empty vectors, so every search returned
  distances read from stale memory. It now defaults to two dimensions, and Haversine needs at least
  two in the constructor, `changeMetric()` and `exactSearch()`.

## 0.2.0 - 2026-10-04

### Added
- In-memory buffer variants of the persistence surface: `saveBuffer(): string`, `loadBuffer()`,
  `viewBuffer()` (read-only, retains its payload), and `static metadataBuffer()`.
- `filteredSearch(array|string $query, callable $filter, int $count = 10): array` — predicate-
  filtered nearest-neighbour search; a throw inside the predicate aborts cleanly, and mutating the
  index from inside the predicate is rejected.
- `changeMetric()` accepts a **callable**: a custom distance receiving the two stored-format
  vectors as packed binary strings. It runs on the hot path, propagates throws, and refuses
  mutation or re-entrancy from inside the callback.
- `static exactSearch(array $vectors, array|string $query, Metric|int $metric, int $count = 10):
  array` — exact brute-force top-k over a caller-supplied dataset, keyed by list position; the
  ground-truth generator for measuring an index's recall on your own data.

### Changed
- The `phpinfo()`/`php --ri usearch` section now reports the upstream USearch pin, thread safety
  (ZTS/NTS), the shipped feature set, and author credit alongside the version and SIMD dispatch.
- `Index::version()` now reports the USearch version the linked build itself declares, instead of a
  compile-time constant — a rebuild against a different pin can no longer silently claim the old
  one.

### Fixed
- Documentation: the prebuilt-install example pointed at a wrong asset name, and the stated glibc
  floor now matches the released binaries (2.34, per each release's provenance records).

## 0.1.0 - 2026-10-03

### Added
- In-process vector similarity search (HNSW) backed by a vendored build of USearch 2.26.2.
- Core `Usearch\Index` surface: construction, `add`, `search`, `get`, `contains`, `count`,
  `remove`, `rename`, `clear`, `reserve`.
- File persistence via `save()`, `load()`, and memory-mapped `view()`.
- Read-only guard on `view()` instances, preventing `SIGSEGV` on `PROT_READ` memory.
- `Usearch\Metric` int-backed enum covering 10 metric spaces (Cosine, Inner Product, L2², Haversine,
  Divergence, Pearson, Jaccard, Hamming, Tanimoto, Sorensen).
- `Usearch\Scalar` int-backed enum covering 11 quantization formats (F32, F64, F16, I8, B1, BF16,
  E5M2, E4M3, U8, E2M3, E3M2).
- Vector marshalling supporting PHP float arrays and packed binary strings (`float32` little-endian)
  with strict dimension bounds checking.
- Static diagnostic helpers: `version()`, `hardwareAccelerationCompiled()`,
  `hardwareAccelerationAvailable()`, and `metadata()`.
- Static `distance()` helper for arbitrary vector pairs under the index metric.
- Introspection accessors: `size()`, `capacity()`, `dimensions()`, `connectivity()`,
  `expansionAdd()`, `expansionSearch()`, `threadsAdd()`, `threadsSearch()`, `memoryUsage()`,
  `serializedLength()`, `hardwareAcceleration()`.
- PIE-compatible `composer.json` manifest and `package.xml` for PECL tooling.
- Full phpt behavioural test suite and Valgrind memory churn test, covering empty indexes,
  oversized `k`, non-finite vector components, multi-key groups, corrupt and truncated index files,
  and the refused `clone`.
- `recall@10` quality gate over Fashion-MNIST (MIT), fetched and SHA-256-verified by
  `tools/fetch-dataset.sh`. Measured 0.9990 mean at 30,000 build vectors.
- Metric-correctness gate (`tests/quality/metrics.php`): `distance()` compared against reference
  arithmetic written independently in PHP for L2², Cosine, Inner Product, Haversine, and Pearson,
  plus an assertion that the `Metric` case values are the upstream kind constants.
- `tools/benchmark.php` and `tools/benchmark-compare.php`, reporting real `VmRSS`/`VmHWM` from
  `/proc/self/status` rather than Zend MM alone.

### Changed
- `usearch_arginfo.h` is now generated from `usearch.stub.php` rather than hand-maintained, and a
  CI step fails on drift. Reflection signatures for `add()`, `threadsAdd()`, `threadsSearch()`, and
  `changeMetric()` were corrected to match the stub.
- `search()` clamps an oversized `count` to the index size instead of attempting an allocation that
  fails uncatchably.

### Fixed
- `distance()` on any quantized index other than `F32` measured the wrong values; on a `B1` index
  with a binary-set metric it returned `NaN` for `Hamming`, `Jaccard`, and `Tanimoto`, and read past
  the end of the vector for `Sorensen`. Two faults compounded: the call hardcoded `F32` as the
  buffer format regardless of the index's quantization, and the C-visible scalar-kind enum was
  being reinterpreted as the internal C++ enum, which does not share its numbering (C `b1 = 5`
  against C++ `b1x8_k = 1`), so `B1` vectors were quantized as a different width entirely. Buffers
  are now quantized through the core's own casters and measured through the index's own metric.
- `clone $index` raised a segmentation fault on destruction; cloning is now refused by the engine
  with `Error: Trying to clone an uncloneable object of class Usearch\Index`.
- `threadsAdd()` / `threadsSearch()` reported the expansion value instead of a thread count, and
  their setters were unguarded on a read-only `view()` index.
- `threadsAdd()` / `threadsSearch()` readback kept values set before a `load()` or `view()` even
  though both replace the handle with one whose budgets came from the file; the readback now
  resets alongside `read_only`.
- `expansionSearch()` lacked the read-only guard `expansionAdd()` applies.
- Haversine indexes created without an explicit `dimensions` were unusable through the marshalling
  layer.
- `load()` / `view()` with a corrupt or truncated file now raise `Usearch\Exception` rather than
  reading past the mapping.
