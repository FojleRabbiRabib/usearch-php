# Security Guide — usearch-php

Threat model, boundary rules, and operational safeguards for in-process vector search.

---

## 1. Threat model

The extension runs in the host PHP process (CLI or php-fpm worker). Vectors from callers are
treated as **untrusted input**. Index files are checked as far as the table below says, but the
neighbour graph inside them is not validated, so load only files you trust.

| Asset | Attack vector | Mitigation |
|---|---|---|
| Process memory | Corrupt/malicious index file | The file header, vector matrix size and row width are validated before anything is allocated or mapped. **The serialized graph is not validated**: a corrupt graph is usually refused with `Usearch\Exception`, but it can also crash the process, so load only index files you wrote or otherwise trust (see §2). |
| Host heap | Enormous capacity reservation | `reserve()` (and the growth `add()` performs) asks the allocator for the key table first and raises `Usearch\Exception` ("Out of memory!") when it cannot be served; thread counts and index creation fail closed the same way. Memory the host grants but cannot back (overcommit) is not detected, and neither is the same-size table the core allocates to reclaim removed entries: `add()`, `reserve()` or a thread setter on an index that has seen heavy `remove()` churn can still end the process when memory is exhausted. |
| Stability | Mutation on `view()` (mmap) | Checked at the Zend layer (the `read_only` guard) before any native call, so a mutation of a viewed index raises `Usearch\Exception` instead of writing to the read-only mapping. |
| Data integrity | Vector length mismatches | Strict length check against index `dimensions` before touching memory; raises `ValueError` with actual and expected sizes. |
| Floating-point | NaN / Inf components | Accepted and passed to upstream; the distance function determines output. Upstream bounds distance values per metric space. |
| Process safety | C++ exceptions | Every call into the native core goes through a bridge wrapper that catches any C++ exception and raises it as `Usearch\Exception` (`Native index failure: …`). The vendored core keeps its internal assertions enabled, and they throw. Two hazards remain outside that net: a throw inside a core function that upstream declares `noexcept` (allocation inside the key table, reading a file's graph) cannot be caught and ends the process, and a damaged graph can send the core out of bounds. Both are why only trusted index files should be loaded (see the first row). After a native failure while mutating an index (`add()`, `remove()`, `rename()`), discard that index. |

---

## 2. Loading index files

- **Load only trusted index files.** Metadata and vector-matrix checks catch truncation and wrong
  dimensions, but the neighbour graph that follows is read as written, so a deliberately damaged
  file can still crash the process. Load files your own code produced, and keep them where nobody
  else can write.
- **Inspect metadata first:** call `Index::metadata($path)` before `load()` or `view()`. It validates
  the file header without reading the full vector graph.
- **Prefer `view()` over `load()` for shared serving:** memory-mapped pages cannot be modified,
  and the kernel discards them under memory pressure without swapping. A view does not make an
  untrusted file safe; the graph is read in place and is not validated either.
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
