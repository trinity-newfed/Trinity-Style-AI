package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"database/sql"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"

	_ "github.com/go-sql-driver/mysql"
	"github.com/joho/godotenv"
	"github.com/redis/go-redis/v9"
)

const (
	maxFileSize       int64 = 10 << 20
	maxRequestsWindow int64 = 60
	rateWindowSec     int   = 60
)

const (
	TierBronze  = 1
	TierSilver  = 2
	TierGold    = 3
	TierDiamond = 4

	scoreEpochMilli int64 = 1767225600000

	agingWindowSec float64 = 60.0

	pendingZSetKey = "ai_pending_tasks_zset"
	pendingHashKey = "ai_pending_tasks"
)

var (
	validTaskIDRegex    = regexp.MustCompile(`^task_[0-9a-fA-F]{16,64}$`)
	validPHPSessIDRegex = regexp.MustCompile(`^[a-zA-Z0-9,-]{10,128}$`)
)

type App struct {
	DB                  *sql.DB
	Redis               *redis.Client
	PHPSessionVerifyURL string
	SessionHTTPClient   *http.Client
	UpstreamSSEURL      string
	UpstreamHTTPClient  *http.Client
	FastAPIURL          string
}

type SessionVerifyResponse struct {
	Authenticated bool   `json:"authenticated"`
	UserID        int64  `json:"user_id"`
	CSRFToken     string `json:"csrf_token"`
	Message       string `json:"message"`
}

type TaskPayload struct {
	TaskID      string `json:"task_id"`
	UserID      int64  `json:"user_id"`
	UserTier    int    `json:"user_tier"`
	ImageBase64 string `json:"image_base64"`
	Color       string `json:"color"`
	ProductID   int64  `json:"product_id"`
	ProductImg  string `json:"product_img"`
	CreatedAt   int64  `json:"created_at"`
}

type TaskStatus struct {
	Status   string `json:"status"`
	Progress int    `json:"progress"`
	Owner    string `json:"owner"`
	Message  string `json:"message"`
}

func writeJSON(w http.ResponseWriter, statusCode int, payload map[string]any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(statusCode)
	_ = json.NewEncoder(w).Encode(payload)
}

func generateTaskID() (string, error) {
	b := make([]byte, 16)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return "task_" + hex.EncodeToString(b), nil
}

func normalizeTier(tier int) int {
	if tier < TierBronze {
		return TierBronze
	}
	if tier > TierDiamond {
		return TierDiamond
	}
	return tier
}

func CalcPriorityScore(tier int, now time.Time) float64 {
	t := normalizeTier(tier)
	elapsedSec := float64(now.UnixMilli()-scoreEpochMilli) / 1000.0
	return float64(t) - (elapsedSec / agingWindowSec)
}

func tierName(tier int) string {
	switch normalizeTier(tier) {
	case TierDiamond:
		return "diamond"
	case TierGold:
		return "gold"
	case TierSilver:
		return "silver"
	default:
		return "bronze"
	}
}

func setSSEHeaders(w http.ResponseWriter) {
	w.Header().Set("Content-Type", "text/event-stream; charset=utf-8")
	w.Header().Set("Cache-Control", "no-cache, no-transform")
	w.Header().Set("Connection", "keep-alive")
	w.Header().Set("X-Accel-Buffering", "no")
	w.WriteHeader(http.StatusOK)
}

func sendSSEEvent(w http.ResponseWriter, flusher http.Flusher, eventName string, payload any) error {
	raw, err := json.Marshal(payload)
	if err != nil {
		return err
	}
	if eventName != "" {
		if _, err := fmt.Fprintf(w, "event: %s\n", eventName); err != nil {
			return err
		}
	}
	if _, err := fmt.Fprintf(w, "data: %s\n\n", raw); err != nil {
		return err
	}
	flusher.Flush()
	return nil
}

func extractPHPSessID(r *http.Request) string {
	if c, err := r.Cookie("PHPSESSID"); err == nil && strings.TrimSpace(c.Value) != "" {
		return strings.TrimSpace(c.Value)
	}
	if hdr := strings.TrimSpace(r.Header.Get("X-PHP-Session-ID")); hdr != "" {
		return hdr
	}
	return ""
}

// Gửi PHPSESSID tới session_verify.php để xác thực session và lấy user_id + csrf_token
func (a *App) verifyPHPSession(ctx context.Context, phpSessID string) (*SessionVerifyResponse, error) {
	if a.PHPSessionVerifyURL == "" {
		return nil, errors.New("PHP_SESSION_VERIFY_URL is empty")
	}
	if !validPHPSessIDRegex.MatchString(phpSessID) {
		return nil, errors.New("invalid PHPSESSID format")
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodGet, a.PHPSessionVerifyURL, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Cookie", "PHPSESSID="+phpSessID)
	req.Header.Set("X-PHP-Session-ID", phpSessID)
	req.Header.Set("Accept", "application/json")

	resp, err := a.SessionHTTPClient.Do(req)
	if err != nil {
		return nil, fmt.Errorf("request to session_verify.php failed: %w", err)
	}
	defer resp.Body.Close()

	bodyBytes, err := io.ReadAll(io.LimitReader(resp.Body, 64*1024))
	if err != nil {
		return nil, fmt.Errorf("read session_verify response failed: %w", err)
	}

	var data SessionVerifyResponse
	if err := json.Unmarshal(bodyBytes, &data); err != nil {
		return nil, fmt.Errorf("invalid json from session_verify.php (status=%d): %s", resp.StatusCode, string(bodyBytes))
	}

	if resp.StatusCode != http.StatusOK || !data.Authenticated || data.UserID <= 0 {
		if data.Message != "" {
			return nil, errors.New(data.Message)
		}
		return nil, fmt.Errorf("session_verify.php returned status %d", resp.StatusCode)
	}

	return &data, nil
}

func (a *App) handleTryOn(w http.ResponseWriter, r *http.Request) {
	ctx, cancel := context.WithTimeout(r.Context(), 10*time.Second)
	defer cancel()

	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{
			"success": false,
			"message": "This method is not support",
		})
		return
	}

	phpSessID := extractPHPSessID(r)
	var verifiedSession *SessionVerifyResponse

	if phpSessID != "" {
		sessData, verifyErr := a.verifyPHPSession(ctx, phpSessID)
		if verifyErr != nil {
			log.Printf("[auth] session_verify failed for PHPSESSID=%s: %v", phpSessID, verifyErr)
			writeJSON(w, http.StatusUnauthorized, map[string]any{
				"success": false,
				"message": "Session expired.",
			})
			return
		}
		verifiedSession = sessData
	}

	// Kiểm tra CSRF token (ưu tiên đối chiếu với csrf_token từ session_verify.php, fallback cookie csrf_token)
	clientToken := strings.TrimSpace(r.Header.Get("X-CSRF-Token"))
	csrfValid := false

	if verifiedSession != nil && verifiedSession.CSRFToken != "" {
		csrfValid = clientToken != "" && clientToken == verifiedSession.CSRFToken
	}
	if !csrfValid {
		if csrfCookie, err := r.Cookie("csrf_token"); err == nil && csrfCookie.Value != "" && clientToken != "" && clientToken == csrfCookie.Value {
			csrfValid = true
		}
	}

	if !csrfValid {
		writeJSON(w, http.StatusForbidden, map[string]any{
			"success": false,
			"message": "Security validation failed: Request unauthorized.",
		})
		return
	}

	if err := a.Redis.Ping(ctx).Err(); err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Lỗi kết nối Redis: " + err.Error(),
		})
		return
	}

	var userID int64
	if verifiedSession != nil && verifiedSession.UserID > 0 {
		userID = verifiedSession.UserID
	}

	authHeader := strings.TrimSpace(r.Header.Get("Authorization"))
	if userID == 0 && authHeader == "" {
		log.Printf("[auth] missing PHPSESSID and Authorization header")
		writeJSON(w, http.StatusUnauthorized, map[string]any{
			"success": false,
			"message": "Session expired.",
		})
		return
	}

	userTier := TierBronze

	if userID > 0 {
		var (
			nextResetStr sql.NullString
			limitTryOn   sql.NullInt64
			dailyLeft    sql.NullInt64
			dbTier       sql.NullInt64
		)

		err := a.DB.QueryRowContext(
			ctx,
			"SELECT next_limit_reset, user_limit_tryon, user_limit_tryon_daily, user_tier FROM userdata WHERE id = ?",
			userID,
		).Scan(&nextResetStr, &limitTryOn, &dailyLeft, &dbTier)

		if errors.Is(err, sql.ErrNoRows) {
			writeJSON(w, http.StatusUnauthorized, map[string]any{
				"success": false,
				"message": "User not found.",
			})
			return
		}
		if err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]any{
				"success": false,
				"message": "Database error: " + err.Error(),
			})
			return
		}

		if dbTier.Valid {
			userTier = normalizeTier(int(dbTier.Int64))
		}

		if nextResetStr.Valid && nextResetStr.String != "" {
			resetTime, timeErr := time.ParseInLocation("2006-01-02 15:00:00", nextResetStr.String, time.Local)
			if timeErr != nil {
				resetTime, timeErr = time.Parse(time.RFC3339, nextResetStr.String)
			}
			if timeErr == nil && resetTime.After(time.Now()) {
				writeJSON(w, http.StatusOK, map[string]any{
					"success": false,
					"message": fmt.Sprintf("You reached Virtual Try On for today, Your limit reset at: %s", nextResetStr.String),
				})
				return
			}

			totalLimit := int64(0)
			if limitTryOn.Valid {
				totalLimit = limitTryOn.Int64
			}
			_, _ = a.DB.ExecContext(
				ctx,
				"UPDATE userdata SET next_limit_reset = NULL, user_limit_tryon_daily = ? WHERE id = ?",
				totalLimit,
				userID,
			)
		}
	}

	clientIdentifier := fmt.Sprintf("user:%d", userID)
	if userID == 0 {
		clientIdentifier = "token:" + authHeader
	}

	userActiveKey := fmt.Sprintf("user_active_task:%s", clientIdentifier)
	activeTaskID, err := a.Redis.Get(ctx, userActiveKey).Result()
	if err != nil && !errors.Is(err, redis.Nil) {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Redis error: " + err.Error(),
		})
		return
	}

	if activeTaskID != "" {
		rawStatus, statusErr := a.Redis.Get(ctx, fmt.Sprintf("task_status:%s", activeTaskID)).Result()
		if statusErr == nil && rawStatus != "" {
			var st TaskStatus
			if json.Unmarshal([]byte(rawStatus), &st) == nil {
				if st.Status == "pending" || st.Status == "processing" {
					writeJSON(w, http.StatusConflict, map[string]any{
						"success":        false,
						"message":        "Your task is already processing, Please try again after your previous task done!",
						"active_task_id": activeTaskID,
						"status":         st.Status,
					})
					return
				}
			}
		}
	}

	if err := r.ParseMultipartForm(maxFileSize); err != nil {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Invalid multipart form or file too large.",
		})
		return
	}

	file, fileHeader, err := r.FormFile("image")
	if err != nil {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Please upload your image",
		})
		return
	}
	defer file.Close()

	if fileHeader.Size > maxFileSize {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Image size exceed 10MB.",
		})
		return
	}

	imgBytes, err := io.ReadAll(io.LimitReader(file, maxFileSize+1))
	if err != nil || int64(len(imgBytes)) > maxFileSize {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Image size exceed 10MB.",
		})
		return
	}

	detectedMIME := http.DetectContentType(imgBytes)
	if detectedMIME != "image/jpeg" && detectedMIME != "image/png" && detectedMIME != "image/webp" {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "File not support (JPG, PNG, WEBP only).",
		})
		return
	}

	rateKey := fmt.Sprintf("rate_limit:ai_tryon:%s", clientIdentifier)
	currentRequests, err := a.Redis.Get(ctx, rateKey).Int64()
	if err != nil && !errors.Is(err, redis.Nil) {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Redis rate limit error: " + err.Error(),
		})
		return
	}

	if currentRequests >= maxRequestsWindow {
		writeJSON(w, http.StatusTooManyRequests, map[string]any{
			"success": false,
			"message": fmt.Sprintf("Max tryon limit reached(%d limit/%d seconds). Please try again later!", maxRequestsWindow, rateWindowSec),
		})
		return
	}

	pipe := a.Redis.TxPipeline()
	pipe.Incr(ctx, rateKey)
	pipe.Expire(ctx, rateKey, time.Duration(rateWindowSec)*time.Second)
	if _, err := pipe.Exec(ctx); err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Failed to update rate limit.",
		})
		return
	}

	color := strings.TrimSpace(r.FormValue("color"))
	if color == "" {
		color = "white"
	}
	productIDStr := strings.TrimSpace(r.FormValue("product_id"))
	var productID int64 = 1
	if productIDStr != "" {
		if parsedPID, pErr := strconv.ParseInt(productIDStr, 10, 64); pErr == nil && parsedPID > 0 {
			productID = parsedPID
		}
	}

	var productImg string
	err = a.DB.QueryRowContext(
		ctx,
		`SELECT pv.product_img
		 FROM products p
		 JOIN product_variant pv ON p.id = pv.product_id
		 WHERE p.id = ? AND pv.product_color = ?
		 LIMIT 1`,
		productID,
		color,
	).Scan(&productImg)
	if errors.Is(err, sql.ErrNoRows) {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Product variant not found for selected color.",
		})
		return
	}
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Failed to fetch product image: " + err.Error(),
		})
		return
	}

	taskID, err := generateTaskID()
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Failed to generate task ID.",
		})
		return
	}

	now := time.Now()
	payload := TaskPayload{
		TaskID:      taskID,
		UserID:      userID,
		UserTier:    userTier,
		ImageBase64: base64.StdEncoding.EncodeToString(imgBytes),
		Color:       color,
		ProductID:   productID,
		ProductImg:  productImg,
		CreatedAt:   now.Unix(),
	}

	payloadJSON, err := json.Marshal(payload)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Failed to serialize task payload.",
		})
		return
	}

	statusJSON, _ := json.Marshal(TaskStatus{
		Status:   "pending",
		Progress: 0,
		Owner:    clientIdentifier,
		Message:  "Waiting for AI server...",
	})

	score := CalcPriorityScore(userTier, now)

	savePipe := a.Redis.TxPipeline()
	savePipe.Set(ctx, fmt.Sprintf("task_status:%s", taskID), statusJSON, 600*time.Second)
	savePipe.Set(ctx, userActiveKey, taskID, 300*time.Second)
	savePipe.HSet(ctx, pendingHashKey, taskID, payloadJSON)
	savePipe.ZAdd(ctx, pendingZSetKey, redis.Z{
		Score:  score,
		Member: taskID,
	})
	if _, err := savePipe.Exec(ctx); err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Failed to enqueue AI task.",
		})
		return
	}

	writeJSON(w, http.StatusOK, map[string]any{
		"success":    true,
		"message":    "AI process initiated successfully.",
		"task_id":    taskID,
		"user_tier":  userTier,
		"tier_name":  tierName(userTier),
		"zset_score": score,
	})
}

func (a *App) handleStreamProgress(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{
			"success": false,
			"message": "Method not allowed",
		})
		return
	}

	taskID := r.URL.Query().Get("task_id")
	if !validTaskIDRegex.MatchString(taskID) {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Invalid task_id",
		})
		return
	}

	flusher, ok := w.(http.Flusher)
	if !ok {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Streaming unsupported",
		})
		return
	}

	setSSEHeaders(w)

	ctx := r.Context()
	statusKey := fmt.Sprintf("task_status:%s", taskID)

	pollTicker := time.NewTicker(400 * time.Millisecond)
	defer pollTicker.Stop()

	keepAliveTicker := time.NewTicker(15 * time.Second)
	defer keepAliveTicker.Stop()

	maxStreamDuration := time.NewTimer(10 * time.Minute)
	defer maxStreamDuration.Stop()

	lastSentRaw := ""

	checkAndPush := func() (done bool) {
		raw, err := a.Redis.Get(ctx, statusKey).Result()
		if errors.Is(err, redis.Nil) {
			return false
		}
		if err != nil {
			_ = sendSSEEvent(w, flusher, "task_error", map[string]any{
				"success": false,
				"message": "Failed to read task status from Redis",
			})
			return true
		}

		if raw == lastSentRaw {
			return false
		}
		lastSentRaw = raw

		var statusObj map[string]any
		if unmarshalErr := json.Unmarshal([]byte(raw), &statusObj); unmarshalErr != nil {
			return false
		}

		statusStr, _ := statusObj["status"].(string)
		eventName := "progress"
		if statusStr == "complete" {
			eventName = "complete"
		} else if statusStr == "failed" || statusStr == "db_error" {
			eventName = "task_error"
		}

		if sendErr := sendSSEEvent(w, flusher, eventName, map[string]any{
			"success": true,
			"data":    statusObj,
		}); sendErr != nil {
			return true
		}

		return statusStr == "complete" || statusStr == "failed" || statusStr == "db_error"
	}

	if checkAndPush() {
		return
	}

	for {
		select {
		case <-ctx.Done():
			return
		case <-maxStreamDuration.C:
			_ = sendSSEEvent(w, flusher, "task_error", map[string]any{
				"success": false,
				"message": "Task stream timeout",
			})
			return
		case <-keepAliveTicker.C:
			_, _ = fmt.Fprint(w, ": keepalive\n\n")
			flusher.Flush()
		case <-pollTicker.C:
			if checkAndPush() {
				return
			}
		}
	}
}

func (a *App) handleRelayUpstreamSSE(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{
			"success": false,
			"message": "Method not allowed",
		})
		return
	}

	if a.UpstreamSSEURL == "" {
		writeJSON(w, http.StatusServiceUnavailable, map[string]any{
			"success": false,
			"message": "Upstream SSE URL is not configured",
		})
		return
	}

	taskID := r.URL.Query().Get("task_id")
	if taskID != "" && !validTaskIDRegex.MatchString(taskID) {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"success": false,
			"message": "Invalid task_id",
		})
		return
	}

	flusher, ok := w.(http.Flusher)
	if !ok {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Streaming unsupported",
		})
		return
	}

	upstreamReqURL := a.UpstreamSSEURL
	if taskID != "" {
		sep := "?"
		if strings.Contains(upstreamReqURL, "?") {
			sep = "&"
		}
		upstreamReqURL = upstreamReqURL + sep + "task_id=" + taskID
	}

	req, err := http.NewRequestWithContext(r.Context(), http.MethodGet, upstreamReqURL, nil)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"success": false,
			"message": "Failed to build upstream request",
		})
		return
	}
	req.Header.Set("Accept", "text/event-stream")
	if lastEventID := r.Header.Get("Last-Event-ID"); lastEventID != "" {
		req.Header.Set("Last-Event-ID", lastEventID)
	}

	resp, err := a.UpstreamHTTPClient.Do(req)
	if err != nil {
		if r.Context().Err() != nil {
			return
		}
		writeJSON(w, http.StatusBadGateway, map[string]any{
			"success": false,
			"message": "Failed to connect upstream SSE: " + err.Error(),
		})
		return
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		writeJSON(w, resp.StatusCode, map[string]any{
			"success": false,
			"message": fmt.Sprintf("Upstream SSE returned status %d", resp.StatusCode),
		})
		return
	}

	setSSEHeaders(w)

	reader := bufio.NewReader(resp.Body)
	var eventBuf bytes.Buffer

	for {
		line, readErr := reader.ReadBytes('\n')
		if len(line) > 0 {
			_, _ = eventBuf.Write(line)
			trimmed := strings.TrimRight(string(line), "\r\n")
			if trimmed == "" {
				if _, writeErr := w.Write(eventBuf.Bytes()); writeErr != nil {
					return
				}
				flusher.Flush()
				eventBuf.Reset()
			}
		}

		if readErr != nil {
			if eventBuf.Len() > 0 {
				_, _ = w.Write(eventBuf.Bytes())
				flusher.Flush()
			}
			return
		}
	}
}

func buildDSN() string {
	if dsn := strings.TrimSpace(os.Getenv("DB_DSN")); dsn != "" {
		return dsn
	}

	dbHost := strings.TrimSpace(os.Getenv("DB_HOST"))
	dbPort := strings.TrimSpace(os.Getenv("DB_PORT"))
	if dbPort == "" {
		dbPort = "3306"
	}
	dbUser := strings.TrimSpace(os.Getenv("DB_USER"))
	dbPass := os.Getenv("DB_PASSWORD")
	dbName := strings.TrimSpace(os.Getenv("DB_NAME"))

	if dbHost != "" && dbUser != "" && dbName != "" {
		return fmt.Sprintf("%s:%s@tcp(%s:%s)/%s?parseTime=true&charset=utf8mb4", dbUser, dbPass, dbHost, dbPort, dbName)
	}
	return ""
}

func main() {
	_ = godotenv.Load()

	dsn := buildDSN()
	if dsn == "" {
		log.Fatal("Missing DB_DSN")
	}

	db, err := sql.Open("mysql", dsn)
	if err != nil {
		log.Fatalf("DB open error: %v", err)
	}
	defer db.Close()

	db.SetMaxOpenConns(25)
	db.SetMaxIdleConns(10)
	db.SetConnMaxLifetime(5 * time.Minute)

	pingCtx, pingCancel := context.WithTimeout(context.Background(), 5*time.Second)
	if pingErr := db.PingContext(pingCtx); pingErr != nil {
		log.Printf("[db] warning: initial ping failed: %v", pingErr)
	}
	pingCancel()

	redisHost := os.Getenv("REDIS_AI_HOST")
	if redisHost == "" {
		redisHost = "trinity_redis_ai"
	}
	redisPort := os.Getenv("REDIS_AI_PORT")
	if redisPort == "" {
		redisPort = "6379"
	}

	rdb := redis.NewClient(&redis.Options{
		Addr: fmt.Sprintf("%s:%s", redisHost, redisPort),
	})
	defer rdb.Close()

	phpVerifyURL := strings.TrimSpace(os.Getenv("PHP_SESSION_VERIFY_URL"))
	if phpVerifyURL == "" {
		phpVerifyURL = "http://trinity_style_web/session_verify.php"
	}

	fastAPIURL := strings.TrimSpace(os.Getenv("FASTAPI_URL"))
	if fastAPIURL == "" {
		fastAPIURL = "http://trinity_fastapi:5000"
	}

	app := &App{
		DB:                  db,
		Redis:               rdb,
		PHPSessionVerifyURL: phpVerifyURL,
		SessionHTTPClient: &http.Client{
			Timeout: 5 * time.Second,
		},
		UpstreamSSEURL: os.Getenv("UPSTREAM_SSE_URL"),
		UpstreamHTTPClient: &http.Client{
			Timeout: 0,
		},
		FastAPIURL: fastAPIURL,
	}

	mux := http.NewServeMux()
	mux.HandleFunc("/api/ai/try-on", app.handleTryOn)
	mux.HandleFunc("/api/ai/chat", app.handleChatAIEnqueue)
	mux.HandleFunc("/api/ai/chat/stream", app.handleChatAIStream)
	mux.HandleFunc("/api/ai/stream", app.handleStreamProgress)
	mux.HandleFunc("/api/ai/stream-relay", app.handleRelayUpstreamSSE)

	addr := ":8080"
	log.Printf("Server listening on %s (session_verify=%s, fastapi=%s)", addr, phpVerifyURL, fastAPIURL)
	if err := http.ListenAndServe(addr, mux); err != nil {
		log.Fatalf("Server failed: %v", err)
	}
}