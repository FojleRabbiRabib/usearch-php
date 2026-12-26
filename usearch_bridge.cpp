/*
 * usearch-php — C++ implementation bridge wrapping vendored USearch core
 * Copyright 2026 Fojle Rabbi (Rabib)
 * SPDX-License-Identifier: Apache-2.0
 */

#include "usearch_bridge.h"

// The vendored C API (c/lib.cpp) has no exception handling, and this build keeps the core's
// assertions live, so a corrupt index file can make it throw out of an extern "C" function. Each
// entry point is therefore compiled under a usearch_core_ name here and published below under its
// public name by a wrapper that catches everything. The public names appear nowhere else in the
// vendored tree, so the rename touches only these definitions.
#define usearch_version usearch_core_version
#define usearch_hardware_acceleration_compiled usearch_core_hardware_acceleration_compiled
#define usearch_hardware_acceleration_available usearch_core_hardware_acceleration_available
#define usearch_init usearch_core_init
#define usearch_free usearch_core_free
#define usearch_serialized_length usearch_core_serialized_length
#define usearch_save usearch_core_save
#define usearch_load usearch_core_load
#define usearch_view usearch_core_view
#define usearch_metadata usearch_core_metadata
#define usearch_save_buffer usearch_core_save_buffer
#define usearch_load_buffer usearch_core_load_buffer
#define usearch_view_buffer usearch_core_view_buffer
#define usearch_metadata_buffer usearch_core_metadata_buffer
#define usearch_size usearch_core_size
#define usearch_capacity usearch_core_capacity
#define usearch_dimensions usearch_core_dimensions
#define usearch_connectivity usearch_core_connectivity
#define usearch_expansion_add usearch_core_expansion_add
#define usearch_expansion_search usearch_core_expansion_search
#define usearch_memory_usage usearch_core_memory_usage
#define usearch_hardware_acceleration usearch_core_hardware_acceleration
#define usearch_change_expansion_add usearch_core_change_expansion_add
#define usearch_change_expansion_search usearch_core_change_expansion_search
#define usearch_change_threads_add usearch_core_change_threads_add
#define usearch_change_threads_search usearch_core_change_threads_search
#define usearch_change_metric_kind usearch_core_change_metric_kind
#define usearch_change_metric usearch_core_change_metric
#define usearch_reserve usearch_core_reserve
#define usearch_add usearch_core_add
#define usearch_contains usearch_core_contains
#define usearch_count usearch_core_count
#define usearch_search usearch_core_search
#define usearch_filtered_search usearch_core_filtered_search
#define usearch_get usearch_core_get
#define usearch_remove usearch_core_remove
#define usearch_rename usearch_core_rename
#define usearch_distance usearch_core_distance
#define usearch_exact_search usearch_core_exact_search
#define usearch_clear usearch_core_clear

#if defined(__GNUC__) || defined(__clang__)
#pragma GCC diagnostic push
#pragma GCC diagnostic ignored "-Wunused-parameter"
#pragma GCC diagnostic ignored "-Wmissing-field-initializers"
#endif

// The core's one read-only open() maps an index for view(). Without close-on-exec, every process a
// script starts would inherit that descriptor for as long as the view lives, so it is added for the
// vendored sources only.
#include <fcntl.h>
static_assert(O_RDONLY == 0, "the read-only flag below is replaced, not extended");
#pragma push_macro("O_RDONLY")
#undef O_RDONLY
#define O_RDONLY O_CLOEXEC

// Pull in the C implementation from the pinned vendored USearch tree
#include "c/lib.cpp"

#pragma pop_macro("O_RDONLY")

#if defined(__GNUC__) || defined(__clang__)
#pragma GCC diagnostic pop
#endif

#undef usearch_version
#undef usearch_hardware_acceleration_compiled
#undef usearch_hardware_acceleration_available
#undef usearch_init
#undef usearch_free
#undef usearch_serialized_length
#undef usearch_save
#undef usearch_load
#undef usearch_view
#undef usearch_metadata
#undef usearch_save_buffer
#undef usearch_load_buffer
#undef usearch_view_buffer
#undef usearch_metadata_buffer
#undef usearch_size
#undef usearch_capacity
#undef usearch_dimensions
#undef usearch_connectivity
#undef usearch_expansion_add
#undef usearch_expansion_search
#undef usearch_memory_usage
#undef usearch_hardware_acceleration
#undef usearch_change_expansion_add
#undef usearch_change_expansion_search
#undef usearch_change_threads_add
#undef usearch_change_threads_search
#undef usearch_change_metric_kind
#undef usearch_change_metric
#undef usearch_reserve
#undef usearch_add
#undef usearch_contains
#undef usearch_count
#undef usearch_search
#undef usearch_filtered_search
#undef usearch_get
#undef usearch_remove
#undef usearch_rename
#undef usearch_distance
#undef usearch_exact_search
#undef usearch_clear

#include <cerrno>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <exception>
#include <limits>
#include <memory>
#include <new>

// Containment: no C++ exception leaves this translation unit through a wrapper. A failure becomes
// an error string and a neutral return value; the extension checks the error after every call. The
// message is copied because what() dies with the exception. A throw inside a function the core
// itself declares noexcept (the neighbour lookup used by traversal, the key table's allocation)
// terminates the process before any catch can run; those paths are closed by checking the input
// first (see key_table_allocatable) or by validating the file, not by catching. A pin bump that adds
// an entry point to usearch.h must add it to the rename list above and to this wrapper list.
namespace
{
thread_local char failure_text[192];

usearch_error_t describe_failure(char const *reason) noexcept
{
	std::snprintf(failure_text, sizeof(failure_text), "Native index failure: %s", reason != nullptr ? reason : "unknown");
	return failure_text;
}

template <typename result_t, typename call_t>
result_t guarded(usearch_error_t *error, result_t fallback, call_t &&call) noexcept
{
	try {
		return call();
	} catch (std::bad_alloc const &) {
		if (error != nullptr)
			*error = "Out of memory!";
	} catch (std::exception const &caught) {
		if (error != nullptr)
			*error = describe_failure(caught.what());
	} catch (...) {
		if (error != nullptr)
			*error = "Native index failure: unknown exception";
	}
	return fallback;
}

template <typename call_t>
void guarded_void(usearch_error_t *error, call_t &&call) noexcept
{
	guarded<int>(error, 0, [&] {
		call();
		return 0;
	});
}

// The core sizes its key table inside a noexcept function with std::allocator, so a capacity the
// host cannot serve ends the process with std::bad_alloc instead of making reserve() return false.
// This asks malloc for the same bytes first, sized the way the core sizes them: 1.5 slots per
// member rounded up to a power of two, then 64 slots of one key and slot pair plus a 16-byte
// header per bucket. An overflow is left for the core, which refuses it cleanly. Memory the host
// grants but cannot back (overcommit) is not detected here, and neither is the same-size table the
// core allocates to reclaim removed entries.
struct key_table_slot_mirror {
	index_dense_t::vector_key_t key;
	index_dense_t::compressed_slot_t slot;
};
static_assert(sizeof(key_table_slot_mirror) == 16, "the key table sizing below assumes 16-byte slots");

bool key_table_allocatable(size_t capacity) noexcept
{
	if (capacity == 0)
		return true;
	checked_size_result_t scaled = checked_mul(capacity, std::size_t{3});
	if (!scaled)
		return true;
	checked_size_result_t needed = checked_divide_round_up(scaled.value, std::size_t{2});
	if (!needed)
		return true;
	checked_size_result_t slots = checked_ceil2(needed.value);
	if (!slots)
		return true;
	checked_size_result_t buckets = checked_divide_round_up(slots.value, std::size_t{64});
	if (!buckets)
		return true;
	checked_size_result_t bytes = checked_mul(buckets.value, std::size_t{64 * sizeof(key_table_slot_mirror) + 16});
	if (!bytes)
		return true;
	// volatile keeps the allocation observable: without it clang folds a malloc that is only
	// null-checked and freed into "always succeeds" and the probe disappears.
	void *volatile probe = std::malloc(bytes.value);
	if (probe == nullptr)
		return false;
	std::free(probe);
	return true;
}
} // namespace

extern "C" {

// These three read static data and touch no index.
char const *usearch_version(void)
{
	return usearch_core_version();
}

char const *usearch_hardware_acceleration_compiled(void)
{
	return usearch_core_hardware_acceleration_compiled();
}

char const *usearch_hardware_acceleration_available(void)
{
	return usearch_core_hardware_acceleration_available();
}

usearch_index_t usearch_init(usearch_init_options_t *options, usearch_error_t *error)
{
	return guarded<usearch_index_t>(error, nullptr, [&] { return usearch_core_init(options, error); });
}

void usearch_free(usearch_index_t index, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_free(index, error); });
}

size_t usearch_serialized_length(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_serialized_length(index, error); });
}

// usearch_load, usearch_view and their two buffer forms catch exceptions but do not check the
// serialized graph. Nothing in the extension calls them: every restore goes through
// usearch_php_restore_index, which does. Keep it that way.
void usearch_load(usearch_index_t index, char const *path, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_load(index, path, error); });
}

void usearch_view(usearch_index_t index, char const *path, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_view(index, path, error); });
}

} // extern "C"

namespace
{
// Where the multi flag sits in the dense header: the 13 versioning bytes, four 1-byte kinds and
// three 8-byte counters come first (see index_dense_head_t).
constexpr size_t offsetof_multi_flag = 13 + 4 + 3 * 8;

// The core's two metadata functions copy the multi byte of an unchecked file into a bool, which
// hands PHP a value that is neither true nor false. Fill the options here and check the byte first.
void fill_metadata(index_dense_metadata_result_t result, usearch_init_options_t *options, usearch_error_t *error)
{
	if (!result) {
		*error = result.error.release();
		return;
	}
	auto multi = static_cast<unsigned char>(result.head_buffer[offsetof_multi_flag]);
	if (multi > 1) {
		*error = "Index metadata has an invalid multi flag";
		return;
	}
	std::uint64_t dimensions = result.head.dimensions;
	if (dimensions == 0 || dimensions > static_cast<std::uint64_t>((std::numeric_limits<std::ptrdiff_t>::max)())) {
		*error = "Index metadata has invalid vector dimensions or scalar kind";
		return;
	}
	// The core converts the kinds of a pre-2.10 header when it reads a file, but not a buffer. The
	// conversion leaves a current header alone, so applying it again is harmless.
	fix_pre_2_10_metadata(result.head);
	options->metric_kind = metric_kind_to_c(result.head.kind_metric);
	options->quantization = scalar_kind_to_c(result.head.kind_scalar);
	options->dimensions = static_cast<size_t>(dimensions);
	options->multi = multi != 0;
	options->connectivity = 0;
	options->expansion_add = 0;
	options->expansion_search = 0;
	options->metric = nullptr;
}
} // namespace

extern "C" {

void usearch_metadata(char const *path, usearch_init_options_t *options, usearch_error_t *error)
{
	guarded_void(error, [&] { fill_metadata(index_dense_metadata_from_path(path), options, error); });
}

void usearch_save_buffer(usearch_index_t index, void *buffer, size_t length, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_save_buffer(index, buffer, length, error); });
}

void usearch_load_buffer(usearch_index_t index, void const *buffer, size_t length, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_load_buffer(index, buffer, length, error); });
}

void usearch_view_buffer(usearch_index_t index, void const *buffer, size_t length, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_view_buffer(index, buffer, length, error); });
}

void usearch_metadata_buffer(void const *buffer, size_t length, usearch_init_options_t *options, usearch_error_t *error)
{
	guarded_void(error, [&] {
		memory_mapped_file_t input(const_cast<byte_t *>(static_cast<byte_t const *>(buffer)), length);
		fill_metadata(index_dense_metadata_from_buffer(input), options, error);
	});
}

size_t usearch_size(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_size(index, error); });
}

size_t usearch_capacity(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_capacity(index, error); });
}

size_t usearch_dimensions(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_dimensions(index, error); });
}

size_t usearch_connectivity(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_connectivity(index, error); });
}

size_t usearch_expansion_add(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_expansion_add(index, error); });
}

size_t usearch_expansion_search(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_expansion_search(index, error); });
}

size_t usearch_memory_usage(usearch_index_t index, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_memory_usage(index, error); });
}

char const *usearch_hardware_acceleration(usearch_index_t index, usearch_error_t *error)
{
	return guarded<char const *>(error, "", [&] { return usearch_core_hardware_acceleration(index, error); });
}

void usearch_change_expansion_add(usearch_index_t index, size_t expansion, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_change_expansion_add(index, expansion, error); });
}

void usearch_change_expansion_search(usearch_index_t index, size_t expansion, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_change_expansion_search(index, expansion, error); });
}

void usearch_change_threads_add(usearch_index_t index, size_t threads, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_change_threads_add(index, threads, error); });
}

void usearch_change_threads_search(usearch_index_t index, size_t threads, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_change_threads_search(index, threads, error); });
}

void usearch_change_metric_kind(usearch_index_t index, usearch_metric_kind_t kind, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_change_metric_kind(index, kind, error); });
}

void usearch_change_metric(usearch_index_t index, usearch_metric_t metric, void *state, usearch_metric_kind_t kind, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_change_metric(index, metric, state, kind, error); });
}

void usearch_reserve(usearch_index_t index, size_t capacity, usearch_error_t *error)
{
	// Only growth is probed: a request at or below the current capacity is a no-op in the core
	// unless removed entries are waiting to be reclaimed, and must not be refused because a second
	// table would not fit beside the first. The reclaim itself allocates inside a noexcept function
	// and cannot be probed from here.
	usearch_error_t probe_error = nullptr;
	size_t current = guarded<size_t>(&probe_error, 0, [&] { return usearch_core_capacity(index, &probe_error); });
	if (probe_error == nullptr && capacity > current && !key_table_allocatable(capacity)) {
		if (error != nullptr)
			*error = "Out of memory!";
		return;
	}
	guarded_void(error, [&] { usearch_core_reserve(index, capacity, error); });
}

void usearch_add(usearch_index_t index, usearch_key_t key, void const *vector, usearch_scalar_kind_t vector_kind, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_add(index, key, vector, vector_kind, error); });
}

bool usearch_contains(usearch_index_t index, usearch_key_t key, usearch_error_t *error)
{
	return guarded<bool>(error, false, [&] { return usearch_core_contains(index, key, error); });
}

size_t usearch_count(usearch_index_t index, usearch_key_t key, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_count(index, key, error); });
}

size_t usearch_search(usearch_index_t index, void const *query_vector, usearch_scalar_kind_t query_kind, size_t count, usearch_key_t *keys,
					  usearch_distance_t *distances, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_search(index, query_vector, query_kind, count, keys, distances, error); });
}

size_t usearch_filtered_search(usearch_index_t index, void const *query_vector, usearch_scalar_kind_t query_kind, size_t count,
							   usearch_filtered_search_callback_t filter, void *filter_state, usearch_key_t *keys, usearch_distance_t *distances,
							   usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] {
		return usearch_core_filtered_search(index, query_vector, query_kind, count, filter, filter_state, keys, distances, error);
	});
}

size_t usearch_get(usearch_index_t index, usearch_key_t key, size_t count, void *vector, usearch_scalar_kind_t vector_kind, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_get(index, key, count, vector, vector_kind, error); });
}

size_t usearch_remove(usearch_index_t index, usearch_key_t key, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_remove(index, key, error); });
}

size_t usearch_rename(usearch_index_t index, usearch_key_t from, usearch_key_t to, usearch_error_t *error)
{
	return guarded<size_t>(error, 0, [&] { return usearch_core_rename(index, from, to, error); });
}

usearch_distance_t usearch_distance(void const *vector_first, void const *vector_second, usearch_scalar_kind_t scalar_kind, size_t dimensions,
									usearch_metric_kind_t metric_kind, usearch_error_t *error)
{
	return guarded<usearch_distance_t>(error, 0.0f, [&] {
		return usearch_core_distance(vector_first, vector_second, scalar_kind, dimensions, metric_kind, error);
	});
}

void usearch_exact_search(void const *dataset, size_t dataset_size, size_t dataset_stride, void const *queries, size_t queries_size,
						  size_t queries_stride, usearch_scalar_kind_t scalar_kind, size_t dimensions, usearch_metric_kind_t metric_kind, size_t count,
						  size_t threads, usearch_key_t *keys, size_t keys_stride, usearch_distance_t *distances, size_t distances_stride,
						  usearch_error_t *error)
{
	guarded_void(error, [&] {
		usearch_core_exact_search(dataset, dataset_size, dataset_stride, queries, queries_size, queries_stride, scalar_kind, dimensions, metric_kind,
								  count, threads, keys, keys_stride, distances, distances_stride, error);
	});
}

void usearch_clear(usearch_index_t index, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_core_clear(index, error); });
}
}

// The bridge owns the C-visible surface, so this file is also where the C API's
// missing pieces live. usearch_distance() takes raw buffers and a scalar kind
// and does not convert, so a caller comparing against a quantized index needs
// the f32-to-stored-format conversion the C API never exposes. Both functions
// below dispatch to the core's own casters (cast_gt<> in index_plugins.hpp) —
// the same functions add() and get() use — rather than restating the rules,
// which are not element-wise: the 8-bit formats rescale by vector magnitude.
//
// Every scalar-kind argument arriving from C is a usearch_scalar_kind_t and
// every internal use needs a unum::usearch::scalar_kind_t. The two enums do
// not share numbering — C has b1 = 5 and f32 = 1, C++ has b1x8_k = 1 and
// f32_k = 11 — so the conversion is scalar_kind_to_cpp(), never a cast. A cast
// silently quantized B1 vectors as E5M2, which is a different width entirely.

#include <new>
#include <usearch/index_plugins.hpp>

extern "C" usearch_index_t usearch_php_empty_index(void)
{
	return guarded<usearch_index_t>(nullptr, nullptr, [] { return static_cast<usearch_index_t>(new (std::nothrow) index_dense_t()); });
}

extern "C" void usearch_php_index_kinds(usearch_index_t index, usearch_metric_kind_t *metric, usearch_scalar_kind_t *scalar)
{
	auto const &dense = *static_cast<index_dense_t *>(index);
	*metric = metric_kind_to_c(dense.metric().metric_kind());
	*scalar = scalar_kind_to_c(dense.metric().scalar_kind());
}

template <typename sink_t>
static serialization_result_t usearch_php_save_custom_stream(index_dense_t const &index, sink_t &&sink)
{
	bool first = true;
	bool marked = false;
	std::uint32_t rows = 0;
	return index.save_to_stream([&](void const *bytes, size_t length) {
		// The default stream writes two dimensions, one chunk per stored row
		// (including deleted rows), then the dense header and the graph.
		if (first) {
			std::uint32_t dimensions[2];
			if (length != sizeof(dimensions))
				return false;
			std::memcpy(dimensions, bytes, sizeof(dimensions));
			rows = dimensions[0];
			first = false;
		} else if (rows != 0) {
			--rows;
		} else if (!marked) {
			index_dense_head_buffer_t header;
			if (length != sizeof(header))
				return false;
			std::memcpy(header, bytes, sizeof(header));
			index_dense_head_t{header}.kind_metric = metric_kind_t::unknown_k;
			marked = true;
			return sink(header, sizeof(header));
		}
		return sink(bytes, length);
	});
}

// The core's file writer discards what fclose() reports, so a last flush that failed (a full disk,
// a quota, a file size limit) left a truncated index and no error. Both kinds of save own the file
// here and check it.
static void usearch_php_save_file(index_dense_t const &index, bool custom, char const *path, usearch_error_t *error)
{
	std::unique_ptr<std::FILE, int (*)(std::FILE *)> file(std::fopen(path, "wb"), &std::fclose);
	if (!file) {
		*error = std::strerror(errno);
		return;
	}
	int failure = 0;
	auto sink = [&](void const *bytes, size_t count) {
		if (count == 0 || std::fwrite(bytes, count, 1, file.get()) == 1)
			return true;
		failure = errno;
		return false;
	};
	serialization_result_t result = custom ? usearch_php_save_custom_stream(index, sink) : index.save_to_stream(sink);
	if (std::fclose(file.release()) != 0 && failure == 0)
		failure = errno;
	if (failure != 0) {
		result.error.release();
		*error = std::strerror(failure);
	} else if (!result) {
		*error = result.error.release();
	}
}

extern "C" void usearch_save(usearch_index_t index, char const *path, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_php_save_file(*static_cast<index_dense_t *>(index), false, path, error); });
}

static void usearch_php_save_custom_unguarded(usearch_index_t index, char const *path, void *buffer, size_t length, usearch_error_t *error)
{
	auto const &dense = *static_cast<index_dense_t *>(index);
	if (path != nullptr) {
		usearch_php_save_file(dense, true, path, error);
		return;
	}

	auto *next = static_cast<byte_t *>(buffer);
	auto result = usearch_php_save_custom_stream(dense, [&](void const *bytes, size_t count) {
		if (count > length)
			return false;
		std::memcpy(next, bytes, count);
		next += count;
		length -= count;
		return true;
	});
	if (!result)
		*error = result.error.release();
	else if (length != 0)
		*error = "Unexpected custom index serialization length";
}

extern "C" void usearch_php_save_custom(usearch_index_t index, char const *path, void *buffer, size_t length, usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_php_save_custom_unguarded(index, path, buffer, length, error); });
}

struct usearch_php_dense_layout {
	std::uint32_t dimensions[2];
	index_dense_head_buffer_t header;
	size_t header_offset;
};

// The serialized proximity graph is read by the core as written: a neighbour slot past the node
// table, a negative level or a neighbour list longer than its record is an out-of-bounds read the
// first time the graph is walked. This checks the same bytes the core is about to use, in the order
// it consumes them: the graph header, the array of node levels, then each node record. It never
// throws, because the core calls it from a noexcept function; the one allocation uses nothrow new.
// It rejects what the core would read out of bounds, not what is merely unusual: self-links,
// duplicates and trailing bytes are left alone.
struct usearch_php_graph_checker {
	using slot_t = index_dense_t::compressed_slot_t;
	using level_type = std::int16_t;
	using count_type = std::uint32_t;
	static constexpr size_t node_head_bytes = sizeof(index_dense_t::vector_key_t) + sizeof(level_type);
	// A node's level is the logarithm of a uniform double, scaled by the connectivity, so even at
	// connectivity 2 it stays near 60. The cap is far above that, and far below the 32767 where the
	// core's own `level <= node.level()` loops wrap around and never end.
	static constexpr level_type level_cap = 255;

	usearch_php_graph_checker(std::uint64_t rows_in, size_t remaining_in) noexcept : rows(rows_in), remaining(remaining_in) {}

	usearch_error_t error = nullptr;

	bool done() const noexcept { return stage == stage_t::done; }

	// The loader asks for an empty read when it cannot allocate a node; going on would leave a null
	// node in the table. The same refusal serves the key-table probe.
	bool refuse_out_of_memory() noexcept { return fail("Out of memory!"); }

	// How many bytes the next call to feed() must carry; zero once the graph is complete.
	size_t expected() const noexcept
	{
		switch (stage) {
		case stage_t::header:
			return sizeof(index_serialized_header_t);
		case stage_t::levels:
			return size * sizeof(level_type);
		case stage_t::nodes:
			return node_bytes(levels[next_node]);
		case stage_t::done:
			break;
		}
		return 0;
	}

	bool feed(void const *bytes, size_t count) noexcept
	{
		if (count != expected() || count == 0)
			return fail("Index graph was read in an unexpected shape");
		auto const *data = static_cast<std::uint8_t const *>(bytes);
		switch (stage) {
		case stage_t::header:
			return feed_header(data);
		case stage_t::levels:
			return feed_levels(data, count);
		case stage_t::nodes:
			return feed_node(data);
		case stage_t::done:
			break;
		}
		return fail("Index graph has unexpected trailing reads");
	}

  private:
	enum class stage_t { header,
						 levels,
						 nodes,
						 done };

	stage_t stage = stage_t::header;
	std::uint64_t rows;
	size_t remaining;
	size_t size = 0;
	size_t connectivity = 0;
	size_t connectivity_base = 0;
	size_t entry_slot = 0;
	size_t next_node = 0;
	level_type max_level = 0;
	std::unique_ptr<level_type[]> levels;

	bool fail(usearch_error_t message) noexcept
	{
		error = message;
		return false;
	}

	size_t node_bytes(level_type level) const noexcept
	{
		return node_head_bytes + sizeof(count_type) + connectivity_base * sizeof(slot_t) +
			   static_cast<size_t>(level) * (sizeof(count_type) + connectivity * sizeof(slot_t));
	}

	template <typename value_at>
	static value_at load(std::uint8_t const *at) noexcept
	{
		value_at value;
		std::memcpy(&value, at, sizeof(value));
		return value;
	}

	bool feed_header(std::uint8_t const *data) noexcept
	{
		auto header = load<index_serialized_header_t>(data);
		if (header.size != rows)
			return fail("Index graph size does not match the number of vectors");
		if (header.size == 0) {
			stage = stage_t::done;
			return true;
		}

		auto members = checked_size_from_u64(header.size);
		auto wanted_connectivity = checked_size_from_u64(header.connectivity);
		auto wanted_base = checked_size_from_u64(header.connectivity_base);
		if (!members || !wanted_connectivity || !wanted_base)
			return fail("Index graph is too large");
		index_config_t config(wanted_connectivity.value, wanted_base.value);
		unum::usearch::error_t invalid = config.validate();
		if (invalid) {
			(void)invalid.release();
			return fail("Index graph connectivity is invalid");
		}
		if (header.max_level > static_cast<std::uint64_t>(level_cap) || header.entry_slot >= header.size)
			return fail("Index graph entry point is invalid");

		auto levels_bytes = checked_mul(members.value, sizeof(level_type));
		auto levels_end = levels_bytes ? checked_add(sizeof(index_serialized_header_t), levels_bytes.value) : checked_size_overflow();
		if (!levels_end || levels_end.value > remaining)
			return fail("Index graph node levels exceed the available input");
		levels.reset(new (std::nothrow) level_type[members.value]);
		if (!levels)
			return refuse_out_of_memory();

		size = members.value;
		connectivity = config.connectivity;
		connectivity_base = config.connectivity_base;
		entry_slot = static_cast<size_t>(header.entry_slot);
		max_level = static_cast<level_type>(header.max_level);
		stage = stage_t::levels;
		return true;
	}

	bool feed_levels(std::uint8_t const *data, size_t count) noexcept
	{
		std::memcpy(levels.get(), data, count);
		size_t level_sum = 0;
		for (size_t i = 0; i != size; ++i) {
			if (levels[i] < 0 || levels[i] > level_cap)
				return fail("Index graph has an invalid node level");
			level_sum += static_cast<size_t>(levels[i]);
		}
		if (levels[entry_slot] < max_level)
			return fail("Index graph entry point is below its top level");

		// Every node record, summed, must fit the input that follows the levels.
		auto per_level = checked_mul_add(connectivity, sizeof(slot_t), sizeof(count_type));
		auto base = checked_mul_add(connectivity_base, sizeof(slot_t), sizeof(count_type));
		auto upper = per_level ? checked_mul(per_level.value, level_sum) : checked_size_overflow();
		auto fixed = base ? checked_mul(size, base.value + node_head_bytes) : checked_size_overflow();
		auto nodes = upper && fixed ? checked_add(upper.value, fixed.value) : checked_size_overflow();
		auto used = nodes ? checked_add(sizeof(index_serialized_header_t) + count, nodes.value) : checked_size_overflow();
		if (!used || used.value > remaining)
			return fail("Index graph node records exceed the available input");

		stage = stage_t::nodes;
		return true;
	}

	bool feed_node(std::uint8_t const *data) noexcept
	{
		auto level = levels[next_node];
		if (load<level_type>(data + sizeof(index_dense_t::vector_key_t)) != level)
			return fail("Index graph node level does not match its record");

		size_t cursor = node_head_bytes;
		for (level_type at = 0; at <= level; ++at) {
			size_t capacity = at == 0 ? connectivity_base : connectivity;
			size_t listed = load<count_type>(data + cursor);
			if (listed > capacity)
				return fail("Index graph neighbour list is longer than its record");
			for (size_t i = 0; i != listed; ++i) {
				size_t slot = load<slot_t>(data + cursor + sizeof(count_type) + i * sizeof(slot_t));
				if (slot >= size || (at > 0 && levels[slot] < at))
					return fail("Index graph links to a missing node or level");
			}
			cursor += sizeof(count_type) + capacity * sizeof(slot_t);
		}

		if (++next_node == size)
			stage = stage_t::done;
		return true;
	}
};

template <typename read_at_t>
static usearch_error_t usearch_php_check_dense_layout(size_t length, read_at_t &&read_at, usearch_php_dense_layout &layout)
{
	if (length < sizeof(layout.dimensions) || !read_at(0, layout.dimensions, sizeof(layout.dimensions)))
		return "Index is missing its vector matrix dimensions";

	auto rows = layout.dimensions[0];
	auto columns = layout.dimensions[1];
	auto offset = checked_mul_add(rows, columns, sizeof(layout.dimensions));
	if (!offset || offset.value > length || sizeof(layout.header) > length - offset.value)
		return "Index vector matrix or metadata exceeds the available input";
	if (rows > static_cast<std::uint64_t>(default_free_value<index_dense_t::compressed_slot_t>()) ||
		!checked_mul(rows, sizeof(byte_t *)) || (rows != 0 && columns == 0))
		return "Index vector row count exceeds the native limits";

	layout.header_offset = offset.value;
	if (!read_at(layout.header_offset, layout.header, sizeof(layout.header)))
		return "Index metadata could not be read";
	if (std::memcmp(layout.header, default_magic(), std::strlen(default_magic())) != 0)
		return "Index metadata has an invalid magic header";

	index_dense_head_buffer_t normalized;
	std::memcpy(normalized, layout.header, sizeof(normalized));
	index_dense_head_t head{normalized};
	fix_pre_2_10_metadata(head);
	// The core makes these checks too, with the same messages. A view hands it the mapping only after
	// the graph has been walked, so a file written with other key or slot widths would otherwise be
	// reported as a corrupt graph there.
	if (head.version_major != USEARCH_VERSION_MAJOR)
		return "File format may be different, please rebuild";
	if (head.kind_key != unum::usearch::scalar_kind<index_dense_t::vector_key_t>())
		return "Key type doesn't match, consider rebuilding";
	if (head.kind_compressed_slot != unum::usearch::scalar_kind<index_dense_t::compressed_slot_t>())
		return "Slot type doesn't match, consider rebuilding";
	auto dimensions = checked_size_from_u64(head.dimensions);
	auto bits = bits_per_scalar(head.kind_scalar);
	if (!dimensions || dimensions.value == 0 ||
		dimensions.value > static_cast<size_t>((std::numeric_limits<std::ptrdiff_t>::max)()) ||
		bits == 0 || scalar_kind_to_c(head.kind_scalar) == usearch_scalar_unknown_k)
		return "Index metadata has invalid vector dimensions or scalar kind";

	auto bit_count = checked_mul(dimensions.value, bits);
	auto width = bit_count ? checked_divide_round_up(bit_count.value, CHAR_BIT) : checked_size_overflow();
	if (!width || width.value != columns)
		return "Index vector row width does not match its dimensions and scalar kind";
	// The constructor refuses a built-in metric that has no implementation for the scalar kind; a
	// file can name one anyway, and the first search would call a null distance function.
	if (index_dense_t::metric_t::builtin(dimensions.value, head.kind_metric, head.kind_scalar).missing())
		return "Index metric does not support its scalar kind";
	// Haversine reads a latitude and a longitude from every vector.
	if (head.kind_metric == metric_kind_t::haversine_k && dimensions.value < 2)
		return "Index metric needs at least 2 dimensions";
	// A flag holding anything but 0 or 1 is not a valid bool for the core to read.
	if (static_cast<unsigned char>(layout.header[offsetof_multi_flag]) > 1)
		return "Index metadata has an invalid multi flag";
	return nullptr;
}

template <typename read_at_t>
static void usearch_php_load_checked(index_dense_t &index, size_t length, read_at_t &&read_at, usearch_error_t *error)
{
	usearch_php_dense_layout layout;
	*error = usearch_php_check_dense_layout(length, read_at, layout);
	if (*error)
		return;

	size_t offset = 0;
	size_t graph_start = layout.header_offset + sizeof(layout.header);
	usearch_php_graph_checker graph(layout.dimensions[0], length - graph_start);
	// Replay the validated prefix and metadata. A changed file cannot replace
	// either one between preflight and allocation by the streamed loader. The graph is
	// checked on the bytes the loader has just been handed, so it cannot change after the check.
	auto result = index.load_from_stream([&](void *destination, size_t count) {
		if (count == 0)
			return offset < graph_start || graph.done() || graph.refuse_out_of_memory();
		if (!destination || count > length - offset)
			return false;

		if (offset == 0 && count == sizeof(layout.dimensions))
			std::memcpy(destination, layout.dimensions, count);
		else if (offset == layout.header_offset && count == sizeof(layout.header))
			std::memcpy(destination, layout.header, count);
		else if (!read_at(offset, destination, count))
			return false;
		if (offset >= graph_start && !graph.feed(destination, count))
			return false;
		offset += count;
		// With the last node read, the core builds its key table inside a noexcept function. Probe the
		// allocation now, while the whole index is in memory, so a refusal can still be raised.
		if (graph.done() && !key_table_allocatable(layout.dimensions[0]))
			return graph.refuse_out_of_memory();
		return true;
	});
	// A graph the checker refused is reported as such, whatever generic failure the loader raised.
	if (graph.error) {
		if (!result)
			(void)result.error.release();
		*error = graph.error;
	} else if (!result) {
		*error = result.error.release();
	} else if (!graph.done()) {
		*error = "Index graph was not fully validated";
	}
}

// The core's mapped file decides what to close by whether it was given a path, not by whether it
// opened anything: destroyed after a failed open, it closes descriptor 0, which belongs to someone
// else (stdin, or the FastCGI socket). A failed open holds no descriptor and no mapping, so such an
// object is left undestroyed.
struct usearch_php_view_input {
	union {
		memory_mapped_file_t file;
	};
	serialization_result_t opened;

	usearch_php_view_input(char const *path, void const *buffer, size_t length) noexcept
	{
		if (path)
			new (&file) memory_mapped_file_t(path);
		else
			new (&file) memory_mapped_file_t(const_cast<byte_t *>(static_cast<byte_t const *>(buffer)), length);
		opened = file.open_if_not();
	}
	~usearch_php_view_input() noexcept
	{
		if (file)
			file.~memory_mapped_file_t();
	}
	usearch_php_view_input(usearch_php_view_input const &) = delete;
	usearch_php_view_input &operator=(usearch_php_view_input const &) = delete;
};

static void usearch_php_restore_index_unguarded(usearch_index_t handle, char const *path, void const *buffer, size_t length, bool view,
												usearch_error_t *error)
{
	auto &index = *static_cast<index_dense_t *>(handle);
	if (path && !view) {
		input_file_t file(path);
		auto opened = file.open_if_not();
		if (!opened) {
			*error = opened.error.release();
			return;
		}
		if (!file.seek_to_end() || !file.infer_progress(length)) {
			*error = "Could not determine the length of the index file";
			return;
		}
		size_t position = length;
		usearch_php_load_checked(
			index, length, [&](size_t offset, void *destination, size_t count) {
				if (offset != position && !file.seek_to(offset))
					return false;
				auto result = file.read(destination, count);
				if (!result) {
					result.error.release();
					return false;
				}
				position = offset + count;
				return true;
			},
			error);
		return;
	}

	usearch_php_view_input mapping(path, buffer, length);
	if (!mapping.opened) {
		*error = mapping.opened.error.release();
		return;
	}
	memory_mapped_file_t &input = mapping.file;
	auto read_at = [&](size_t offset, void *destination, size_t count) {
		std::memcpy(destination, input.data() + offset, count);
		return true;
	};
	if (!view) {
		usearch_php_load_checked(index, input.size(), read_at, error);
		return;
	}

	usearch_php_dense_layout layout;
	*error = usearch_php_check_dense_layout(input.size(), read_at, layout);
	if (*error)
		return;
	// A view reads the graph in place, so check it in place before the core is handed the mapping.
	size_t graph_start = layout.header_offset + sizeof(layout.header);
	usearch_php_graph_checker graph(layout.dimensions[0], input.size() - graph_start);
	for (size_t at = graph_start; !graph.done();) {
		size_t wanted = graph.expected();
		if (wanted > input.size() - at || !graph.feed(input.data() + at, wanted))
			break;
		at += wanted;
	}
	if (!graph.done()) {
		*error = graph.error ? graph.error : "Index graph exceeds the available input";
		return;
	}
	auto result = index.view(std::move(input));
	if (!result)
		*error = result.error.release();
}

extern "C" void usearch_php_restore_index(usearch_index_t handle, char const *path, void const *buffer, size_t length, bool view,
										  usearch_error_t *error)
{
	guarded_void(error, [&] { usearch_php_restore_index_unguarded(handle, path, buffer, length, view, error); });
}

extern "C" size_t usearch_php_bytes_per_vector(int scalar_kind, size_t dimensions)
{
	scalar_kind_t kind = scalar_kind_to_cpp((usearch_scalar_kind_t)scalar_kind);
	size_t bits = unum::usearch::bits_per_scalar(kind);
	if (bits == 0)
		return 0;
	return (dimensions * bits + (CHAR_BIT - 1)) / CHAR_BIT;
}

static int usearch_php_quantize_unguarded(void const *from, size_t dimensions, int scalar_kind, void *to)
{
	byte_t const *in = (byte_t const *)from;
	byte_t *out = (byte_t *)to;
	scalar_kind_t kind = scalar_kind_to_cpp((usearch_scalar_kind_t)scalar_kind);

#define USEARCH_PHP_CAST(target)                                                              \
	do {                                                                                      \
		if (!unum::usearch::cast_gt<unum::usearch::f32_t, target>::try_(in, dimensions, out)) \
			return -1;                                                                        \
		return 0;                                                                             \
	} while (0)

	switch (kind) {
	case scalar_kind_t::f64_k:
		USEARCH_PHP_CAST(unum::usearch::f64_t);
	case scalar_kind_t::f32_k:
		USEARCH_PHP_CAST(unum::usearch::f32_t);
	case scalar_kind_t::bf16_k:
		USEARCH_PHP_CAST(unum::usearch::bf16_t);
	case scalar_kind_t::f16_k:
		USEARCH_PHP_CAST(unum::usearch::f16_t);
	case scalar_kind_t::e5m2_k:
		USEARCH_PHP_CAST(unum::usearch::e5m2_t);
	case scalar_kind_t::e4m3_k:
		USEARCH_PHP_CAST(unum::usearch::e4m3_t);
	case scalar_kind_t::e3m2_k:
		USEARCH_PHP_CAST(unum::usearch::e3m2_t);
	case scalar_kind_t::e2m3_k:
		USEARCH_PHP_CAST(unum::usearch::e2m3_t);
	case scalar_kind_t::i8_k:
		USEARCH_PHP_CAST(unum::usearch::i8_t);
	case scalar_kind_t::u8_k:
		USEARCH_PHP_CAST(unum::usearch::u8_t);
	case scalar_kind_t::b1x8_k:
		USEARCH_PHP_CAST(unum::usearch::b1x8_t);
	default:
		return -1;
	}
#undef USEARCH_PHP_CAST
}

extern "C" int usearch_php_quantize(void const *from, size_t dimensions, int scalar_kind, void *to)
{
	return guarded<int>(nullptr, -1, [&] { return usearch_php_quantize_unguarded(from, dimensions, scalar_kind, to); });
}

static int usearch_php_index_distance_unguarded(usearch_index_t index, void const *a, void const *b, double *out)
{
	index_dense_t *dense = (index_dense_t *)index;
	if (dense == nullptr || a == nullptr || b == nullptr || out == nullptr)
		return -1;

	// The metric the index would itself use to compare two stored vectors. Going
	// through it rather than a freshly constructed metric_punned_t is what keeps
	// the bit-packed kinds correct; see the header for what the standalone call
	// does to them.
	*out = (double)dense->metric()((byte_t const *)a, (byte_t const *)b);
	return 0;
}

extern "C" int usearch_php_index_distance(usearch_index_t index, void const *a, void const *b, double *out)
{
	return guarded<int>(nullptr, -1, [&] { return usearch_php_index_distance_unguarded(index, a, b, out); });
}

#if defined(USEARCH_PHP_STATIC_CXX_RUNTIME)
// libstdc++'s own hook for releasing its emergency exception pool; valgrind calls it the
// same way. It is an internal, not a stable API, so config.m4 defines the macro only
// after a link probe proves the archived runtime provides it. It runs from MSHUTDOWN,
// after request shutdown has destroyed every Usearch\Index: no native object outlives it.
namespace __gnu_cxx
{
void __freeres();
}
#endif

extern "C" void usearch_php_runtime_release(void)
{
#if defined(USEARCH_PHP_STATIC_CXX_RUNTIME)
	__gnu_cxx::__freeres();
#endif
}
