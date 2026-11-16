package main

import (
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"
)

var contentRangeRe = regexp.MustCompile(`(?i)^bytes\s+(\d+)-(\d+)/(\d+)\s*$`)

// allowedExts must stay in sync with VideoContainerRules::EXTENSION_SET in PHP (src/VideoContainerRules.php).
var allowedExts = map[string]struct{}{
	"mp4": {}, "m4v": {}, "mov": {}, "3gp": {}, "3g2": {},
	"mkv": {}, "webm": {},
	"ts": {}, "m2ts": {},
	"avi": {}, "wmv": {}, "asf": {}, "flv": {},
	"mpeg": {}, "mpg": {},
	"ogv": {},
}

func normalizeExtFromFilename(filename string) (string, error) {
	base := filepath.Base(strings.ReplaceAll(filename, "\\", "/"))
	ext := strings.TrimPrefix(strings.ToLower(filepath.Ext(base)), ".")
	if ext == "" {
		return "", errors.New("filename must include an extension")
	}
	if len(ext) > 10 {
		return "", errors.New("extension too long")
	}
	for _, c := range ext {
		if (c < 'a' || c > 'z') && (c < '0' || c > '9') {
			return "", errors.New("invalid extension characters")
		}
	}
	if _, ok := allowedExts[ext]; !ok {
		return "", fmt.Errorf("unsupported extension: .%s", ext)
	}
	return ext, nil
}

type config struct {
	ListenAddr    string
	OriginalsDir  string
	MaxUpload     int64
	CorsAllow     string
	ChunkSizeHint int64
	// MinFreeBytes — запас свободного места, который должен остаться после загрузки
	// и перекодирования (HLS примерно равен исходнику, поэтому нужно 2× размера файла).
	MinFreeBytes int64
}

func loadConfig() config {
	listen := getenv("UPLOAD_LISTEN", ":8090")
	dir := getenv("UPLOAD_ORIGINALS_DIR", "./public/storage/originals")
	maxStr := getenv("UPLOAD_MAX_BYTES", strconv.FormatInt(3<<30, 10)) // 3 GiB
	maxBytes, err := strconv.ParseInt(maxStr, 10, 64)
	if err != nil || maxBytes <= 0 {
		maxBytes = 3 << 30
	}
	cors := getenv("UPLOAD_CORS_ALLOW_ORIGIN", "*")
	chunkHint, _ := strconv.ParseInt(getenv("UPLOAD_CHUNK_SIZE_HINT", "8388608"), 10, 64) // 8 MiB
	if chunkHint <= 0 {
		chunkHint = 8 << 20
	}
	minFree, err := strconv.ParseInt(getenv("UPLOAD_MIN_FREE_BYTES", strconv.FormatInt(2<<30, 10)), 10, 64) // 2 GiB
	if err != nil || minFree < 0 {
		minFree = 2 << 30
	}
	return config{
		ListenAddr:    listen,
		OriginalsDir:  dir,
		MaxUpload:     maxBytes,
		CorsAllow:     cors,
		ChunkSizeHint: chunkHint,
		MinFreeBytes:  minFree,
	}
}

// freeBytes — свободное место на диске с каталогом dir.
func freeBytes(dir string) (int64, error) {
	var st syscall.Statfs_t
	if err := syscall.Statfs(dir, &st); err != nil {
		return 0, err
	}
	return int64(st.Bavail) * int64(st.Bsize), nil
}

func getenv(k, def string) string {
	if v := strings.TrimSpace(os.Getenv(k)); v != "" {
		return v
	}
	return def
}

type createUploadRequest struct {
	Filename     string `json:"filename"`
	TotalSize    int64  `json:"total_size"`
	ContentType  string `json:"content_type,omitempty"`
}

type createUploadResponse struct {
	UploadID       string `json:"upload_id"`
	Extension      string `json:"extension"`
	ChunkSizeHint  int64  `json:"chunk_size_hint"`
	MaxUploadBytes int64  `json:"max_upload_bytes"`
}

type errorResponse struct {
	Error string `json:"error"`
}

type uploadSession struct {
	mu        sync.Mutex
	id        string
	ext       string
	totalSize int64
	tempPath  string
	filename  string
}

type sessionStore struct {
	mu       sync.Mutex
	sessions map[string]*uploadSession
	cfg      config
}

func newSessionStore(cfg config) *sessionStore {
	return &sessionStore{sessions: make(map[string]*uploadSession), cfg: cfg}
}

func randomID() (string, error) {
	b := make([]byte, 8)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func corsHeaders(w http.ResponseWriter, r *http.Request, allow string) {
	origin := r.Header.Get("Origin")
	if allow == "*" {
		if origin != "" {
			w.Header().Set("Access-Control-Allow-Origin", origin)
		} else {
			w.Header().Set("Access-Control-Allow-Origin", "*")
		}
	} else {
		w.Header().Set("Access-Control-Allow-Origin", allow)
	}
	w.Header().Set("Access-Control-Allow-Methods", "GET, POST, PUT, OPTIONS")
	w.Header().Set("Access-Control-Allow-Headers", "Content-Type, Content-Range, Accept, Authorization")
	w.Header().Set("Access-Control-Max-Age", "86400")
}

func (s *sessionStore) handleCreate(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, errorResponse{Error: "method not allowed"})
		return
	}
	var req createUploadRequest
	if err := json.NewDecoder(io.LimitReader(r.Body, 1<<20)).Decode(&req); err != nil {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "invalid JSON body"})
		return
	}
	if req.TotalSize <= 0 {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "total_size must be positive"})
		return
	}
	if req.TotalSize > s.cfg.MaxUpload {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: fmt.Sprintf("total_size exceeds max %d bytes", s.cfg.MaxUpload)})
		return
	}
	ext, err := normalizeExtFromFilename(req.Filename)
	if err != nil {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: err.Error()})
		return
	}
	if free, ferr := freeBytes(s.cfg.OriginalsDir); ferr == nil && free < 2*req.TotalSize+s.cfg.MinFreeBytes {
		log.Printf("upload rejected: free=%d need=%d", free, 2*req.TotalSize+s.cfg.MinFreeBytes)
		writeJSON(w, http.StatusInsufficientStorage, errorResponse{Error: "на сервере не хватает места для такого файла"})
		return
	}
	id, err := randomID()
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: "could not generate upload id"})
		return
	}
	tempPath := filepath.Join(s.cfg.OriginalsDir, id+".part")
	sess := &uploadSession{
		id:        id,
		ext:       ext,
		totalSize: req.TotalSize,
		tempPath:  tempPath,
		filename:  req.Filename,
	}
	f, err := os.OpenFile(tempPath, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o644)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: "could not create temp file: " + err.Error()})
		return
	}
	_ = f.Close()

	s.mu.Lock()
	s.sessions[id] = sess
	s.mu.Unlock()

	writeJSON(w, http.StatusCreated, createUploadResponse{
		UploadID:       id,
		Extension:      ext,
		ChunkSizeHint:  s.cfg.ChunkSizeHint,
		MaxUploadBytes: s.cfg.MaxUpload,
	})
}

func parseContentRange(h string) (start, end, total int64, err error) {
	m := contentRangeRe.FindStringSubmatch(strings.TrimSpace(h))
	if m == nil {
		return 0, 0, 0, errors.New("invalid Content-Range")
	}
	start, err = strconv.ParseInt(m[1], 10, 64)
	if err != nil {
		return 0, 0, 0, err
	}
	end, err = strconv.ParseInt(m[2], 10, 64)
	if err != nil {
		return 0, 0, 0, err
	}
	total, err = strconv.ParseInt(m[3], 10, 64)
	if err != nil {
		return 0, 0, 0, err
	}
	if end < start || start < 0 {
		return 0, 0, 0, errors.New("invalid byte range")
	}
	return start, end, total, nil
}

func (s *sessionStore) getSession(id string) (*uploadSession, bool) {
	s.mu.Lock()
	defer s.mu.Unlock()
	sess, ok := s.sessions[id]
	return sess, ok
}

func (s *sessionStore) handleChunk(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPut {
		writeJSON(w, http.StatusMethodNotAllowed, errorResponse{Error: "method not allowed"})
		return
	}
	rest := strings.TrimPrefix(r.URL.Path, "/v1/uploads/")
	if !strings.HasSuffix(rest, "/chunk") {
		writeJSON(w, http.StatusNotFound, errorResponse{Error: "not found"})
		return
	}
	id := strings.TrimSuffix(rest, "/chunk")
	if id == "" || strings.Contains(id, "/") {
		writeJSON(w, http.StatusNotFound, errorResponse{Error: "upload not found"})
		return
	}
	sess, ok := s.getSession(id)
	if !ok {
		writeJSON(w, http.StatusNotFound, errorResponse{Error: "upload not found"})
		return
	}

	cr := r.Header.Get("Content-Range")
	start, end, total, err := parseContentRange(cr)
	if err != nil {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "missing or invalid Content-Range (expected bytes START-END/TOTAL)"})
		return
	}

	sess.mu.Lock()
	defer sess.mu.Unlock()

	if total != sess.totalSize {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "Content-Range total does not match session"})
		return
	}
	chunkLen := end - start + 1
	if chunkLen <= 0 {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "invalid chunk length"})
		return
	}

	fi, err := os.Stat(sess.tempPath)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: "temp file missing"})
		return
	}
	current := fi.Size()
	if start != current {
		writeJSON(w, http.StatusConflict, errorResponse{Error: fmt.Sprintf("expected next offset %d, got %d", current, start)})
		return
	}
	if end >= sess.totalSize {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "chunk extends past declared total_size"})
		return
	}
	if start+chunkLen > sess.totalSize {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "chunk overflow"})
		return
	}

	f, err := os.OpenFile(sess.tempPath, os.O_WRONLY, 0o644)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: err.Error()})
		return
	}
	defer f.Close()

	if _, err := f.Seek(start, io.SeekStart); err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: err.Error()})
		return
	}

	written, err := io.Copy(f, io.LimitReader(r.Body, chunkLen))
	if err != nil {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: "read body: " + err.Error()})
		return
	}
	if written != chunkLen {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: fmt.Sprintf("body size %d does not match Content-Range length %d", written, chunkLen)})
		return
	}

	newSize := current + written
	w.Header().Set("Upload-Offset", strconv.FormatInt(newSize, 10))
	w.WriteHeader(http.StatusNoContent)
}

type completeResponse struct {
	OK        bool   `json:"ok"`
	Path      string `json:"path"`
	UploadID  string `json:"upload_id"`
	Extension string `json:"extension"`
	Bytes     int64  `json:"bytes"`
}

func (s *sessionStore) handleComplete(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, errorResponse{Error: "method not allowed"})
		return
	}
	rest := strings.TrimPrefix(r.URL.Path, "/v1/uploads/")
	if !strings.HasSuffix(rest, "/complete") {
		writeJSON(w, http.StatusNotFound, errorResponse{Error: "not found"})
		return
	}
	id := strings.TrimSuffix(rest, "/complete")
	if id == "" || strings.Contains(id, "/") {
		writeJSON(w, http.StatusNotFound, errorResponse{Error: "upload not found"})
		return
	}
	sess, ok := s.getSession(id)
	if !ok {
		writeJSON(w, http.StatusNotFound, errorResponse{Error: "upload not found"})
		return
	}

	sess.mu.Lock()
	defer sess.mu.Unlock()

	fi, err := os.Stat(sess.tempPath)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: "temp file missing"})
		return
	}
	if fi.Size() != sess.totalSize {
		writeJSON(w, http.StatusBadRequest, errorResponse{Error: fmt.Sprintf("incomplete upload: have %d bytes, need %d", fi.Size(), sess.totalSize)})
		return
	}

	finalPath := filepath.Join(s.cfg.OriginalsDir, id+"."+sess.ext)
	if err := os.Rename(sess.tempPath, finalPath); err != nil {
		writeJSON(w, http.StatusInternalServerError, errorResponse{Error: "finalize: " + err.Error()})
		return
	}

	s.mu.Lock()
	delete(s.sessions, id)
	s.mu.Unlock()

	writeJSON(w, http.StatusOK, completeResponse{
		OK:        true,
		Path:      finalPath,
		UploadID:  id,
		Extension: sess.ext,
		Bytes:     fi.Size(),
	})
}

func withCORS(cfg config, h http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		corsHeaders(w, r, cfg.CorsAllow)
		if r.Method == http.MethodOptions {
			w.WriteHeader(http.StatusNoContent)
			return
		}
		h.ServeHTTP(w, r)
	})
}

func main() {
	cfg := loadConfig()
	if err := os.MkdirAll(cfg.OriginalsDir, 0o775); err != nil {
		log.Fatalf("mkdir originals: %v", err)
	}

	store := newSessionStore(cfg)

	mux := http.NewServeMux()
	mux.HandleFunc("/healthz", func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte("ok\n"))
	})
	mux.HandleFunc("/v1/uploads", func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1/uploads" {
			http.NotFound(w, r)
			return
		}
		store.handleCreate(w, r)
	})
	mux.HandleFunc("/v1/uploads/", func(w http.ResponseWriter, r *http.Request) {
		path := r.URL.Path
		switch {
		case strings.HasSuffix(path, "/complete"):
			store.handleComplete(w, r)
		case strings.HasSuffix(path, "/chunk"):
			store.handleChunk(w, r)
		default:
			writeJSON(w, http.StatusNotFound, errorResponse{Error: "not found"})
		}
	})

	addr := cfg.ListenAddr
	log.Printf("upload-service listening on %s, originals=%s max=%d", addr, cfg.OriginalsDir, cfg.MaxUpload)
	srv := &http.Server{
		Addr:              addr,
		Handler:           withCORS(cfg, mux),
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       0, // large uploads
		WriteTimeout:      0,
	}
	if err := srv.ListenAndServe(); err != nil {
		log.Fatal(err)
	}
}
