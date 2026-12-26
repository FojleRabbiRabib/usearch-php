# Security Guide — usearch-php

Threat model, boundary rules, and operational safeguards for in-process vector search.

---

## 1. Threat model

The extension runs in the host PHP process (CLI or php-fpm worker). Vectors from callers are
treated as **untrusted input**. Index files are checked structurally before the core uses them (see
the first row), which is meant to keep a damaged file from crashing the process; it does not make the
contents of a tampered file correct.

| Asset | Attack vector | Mitigation |
|---|---|---|
| Process memory | Corrupt/malicious index file | The file header, vector matrix size and row width are validated before the core reads the index, and so are the format version, key and slot types, the `multi` flag, and that the stored metric has an implementation for the stored scalar kind. The serialized graph is then checked on the bytes the core is about to use, by `load()`, `loadBuffer()`, `view()` and `viewBuffer()` alike: sizes agree with the vectors, connectivity and entry point are in range, no node level is negative, absurdly large or in disagreement with its record, every node record fits the input, no neighbour list is longer than its record, and every neighbour is an existing node that reaches the level it is listed at. A file that fails any of these raises `Usearch\Exception` ("Index graph …") and leaves the index you already had intact. The aim is that a damaged file is refused instead of crashing the process, not that its contents are right: a file edited to hold other vectors, keys or plausible links is accepted, so index files should still come from a source you trust. `metadata()` and `metadataBuffer()` describe the header without these checks; they refuse only a `multi` flag that is not a bool and a dimension count that is zero or too large to report. A successful `metadata()` call does not mean the file will load. |
| Host heap | Enormous capacity reservation | `reserve()` (and the growth `add()` performs) asks the allocator for the key table first and raises `Usearch\Exception` ("Out of memory!") when it cannot be served; thread counts and index creation fail closed the same way. Memory the host grants but cannot back (overcommit) is not detected, and neither is the same-size table the core allocates to reclaim removed entries: `add()`, `reserve()` or a thread setter on an index that has seen heavy `remove()` churn can still end the process when memory is exhausted. Opening a file builds the same table. `load()` probes it once the graph has been read and refuses a node it cannot allocate, so under an address-space limit it raises across almost the whole range of limits that are too small; the core allocates working memory after the probe, and in a band of about 125 KB (measured under `ulimit -v` with a 12.7 MB file) the process still ends. `view()` has no such protection, because the core allocates too much between any probe and the table: in a band of about 2 MB for the same file, running out of address space ends the process. The size of that band grows with the index. |
| Filesystem | Path outside `open_basedir` | With `open_basedir` set, `save()`, `load()`, `view()` and `metadata()` resolve the path as PHP does, apply the same `open_basedir` check PHP's own file functions use, and open exactly the resolved path. A refusal raises `Usearch\Exception` without a warning. Like PHP's file functions, this does not protect against a symlink swapped between the check and the open. |
| Stability | Mutation on `view()` (mmap) | Checked at the Zend layer (the `read_only` guard) before any native call, so a mutation of a viewed index raises `Usearch\Exception` instead of writing to the read-only mapping. |
| Data integrity | Vector length mismatches | Strict length check against index `dimensions` before touching memory; raises `ValueError` with actual and expected sizes. |
| Floating-point | NaN / Inf components | Accepted and passed to upstream; the distance function determines output. Upstream bounds distance values per metric space. |
| Process safety | C++ exceptions | Every call into the native core goes through a bridge wrapper that catches any C++ exception and raises it as `Usearch\Exception` (`Native index failure: …`). The vendored core keeps its internal assertions enabled, and they throw. A throw inside a core function that upstream declares `noexcept` cannot be caught and ends the process; the key-table allocation is the known such path (see the capacity row). After a native failure while mutating an index (`add()`, `remove()`, `rename()`), discard that index. |

---

## 2. Loading index files

- **Prefer files your own code produced.** Truncation, wrong dimensions and a damaged neighbour graph
  are refused on every entrance, but a file that is structurally sound and deliberately edited is
  still accepted and can return wrong results. Keep index files where nobody else can write.
- **Opening reads the whole graph once.** The graph check visits every node record (the vector matrix
  is not read), so `view()` opens in time proportional to the graph rather than instantly, and on a
  cold file it brings every graph page into the page cache: about 20 ms for a 120 MB, 300,000-vector
  file with a warm cache, against about 13 ms before the check. `load()` costs about 10% more.
- **Inspect metadata first:** call `Index::metadata($path)` before `load()` or `view()`. It validates
  the file header without reading the full vector graph.
- **Prefer `view()` over `load()` for shared serving:** memory-mapped pages cannot be modified,
  and the kernel discards them under memory pressure without swapping. Keep the file backing a
  view unchanged for as long as the view exists: the check ran once, when it was opened. That
  includes saving to the same path from this process; write a new file and rename it into place.
- **Restore custom metrics explicitly:** custom indexes saved by this extension use the unknown metric
  marker. After loading, reinstall the original callable before adding, searching, or measuring distance.
  Read-only views reject the marker. For files written by older versions with a built-in label, use a
  trusted source index to regenerate the file with the original callable.
- **Validate the stored vector layout:** load and view check that the vector matrix fits within
  the input and that its declared row width matches the dimensions and scalar format. File loads
  require a seekable input. Keep a file backing a view immutable for the view's lifetime.
- **Verify file sizes:** `serializedLength()` on a healthy index matches the file size. Abnormally
  small or truncated files fail in `load()` and `view()` and raise `Usearch\Exception`.

---

## 3. Resource ceilings

- Each vector requires `(dimensions * scalar_bytes) + (connectivity * 8) + overhead` bytes. A 768-dim
  index with 1,000,000 vectors under `F16` quantization consumes roughly ~2.5 GB of RAM.
- Use `memoryUsage()` to inspect true native allocations; do not rely on PHP's `memory_get_usage()`,
  which tracks Zend MM only and is blind to the C++ allocator.
- Limit max capacity on public endpoints: reject user requests asking for unbounded `count` or
  oversized `capacity` values.

---

## 4. Verifying release artifacts

Every release carries `SHA256SUMS` over all assets and a cosign bundle per asset; every RPM
carries a signature by the release's RPM signing key.

- **Checksums:** `sha256sum -c SHA256SUMS` in the release's asset list.
- **Origin:** each asset is keyless-signed by the release workflow itself, so the signature
  names the exact workflow, repository, and tag. Verify:

  ```bash
  cosign verify-blob --bundle <file>.bundle \
    --certificate-identity \
    https://github.com/FojleRabbiRabib/usearch-php/.github/workflows/release.yml@refs/tags/<tag> \
    --certificate-oidc-issuer https://token.actions.githubusercontent.com \
    <file>
  ```

  A bundle from any other workflow, tag, or repository fails; so does one changed byte.
- **RPM signature:** `rpmkeys --checksig <package>.rpm` must print `digests signatures OK`.

Installed through the package repository, the same guarantees apply automatically: apt
verifies the signed repository metadata (`InRelease`) and every package hash against it;
dnf verifies the metadata (`repo_gpgcheck=1`) and every package signature (`gpgcheck=1`)
against the key the keyring package installs. The first repository download is trust on
first use — compare the fingerprint the setup prints with the one published in the
repository documentation before trusting it. Repository signing subkeys expire yearly and
rotate with an overlap window that ships in a keyring update first; apt rejects repository
metadata older than its `Valid-Until`, while dnf keeps trusting the last metadata it
fetched, which is why the repository re-signs at least every two days.
