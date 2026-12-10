package main

import (
	"bufio"
	"bytes"
	"context"
	"crypto/rand"
	"database/sql"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"

	"github.com/redis/go-redis/v9"
)

const (
	chatPendingKeyPrefix  = "chat-ai-pending:"
	chatPendingZSetKey    = "chat_ai_pending_zset"
	chatPendingHashKey    = "chat_ai_pending_tasks"
	chatCooldownKeyPrefix = "chat_ai_cooldown:"
	chatPendingTTL        = 300 * time.Second
	chatCooldownTTL       = 2 * time.Second
	maxChatBodyBytes      = 64 * 1024
)

type ChatEnqueueRequest struct {
	Message string `json:"message"`
}

type ChatTaskPayload struct {
	TaskID    string `json:"task_id"`
	UserID    int64  `json:"user_id"`
	UserTier  int    `json:"user_tier"`
	Message   string `json:"message"`
	CreatedAt int64  `json:"created_at"`
}

func generateHexTaskID() (string, error) {
	b := make([]byte, 16)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

func (a *App) getChatUserTier(ctx context.Context, userID int64) int {
	if a.DB == nil || userID <= 0 {
		return TierBronze
	}
	var dbTier sql.NullInt64
	err := a.DB.QueryRowContext(ctx, "SELECT user_tier FROM userdata WHERE id = ?", userID).Scan(&dbTier)
	if err != nil || !dbTier.Valid {
		return TierBronze
	}
	return normalizeTier(int(dbTier.Int64))
}

func (a *App) resolveFastAPIURL() string {
	urlStr := strings.TrimSpace(a.FastAPIURL)
	if urlStr == "" {
		urlStr = strings.TrimSpace(os.Getenv("FASTAPI_URL"))
	}
	return strings.TrimRight(urlStr, "/")
}

func (a *App) handleChatAIEnqueue(w http.ResponseWriter, r *http.Request) {
	ctx, cancel := context.WithTimeout(r.Context(), 10*time.Second)
	defer cancel()

	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{
			"error": "Method not allowed",
		})
		return
	}

	phpSessID := extractPHPSessID(r)
	if phpSessID == "" {
		writeJSON(w, http.StatusUnauthorized, map[string]any{
			"error": "Unauthorized",
		})
		return
	}

	sessData, err := a.verifyPHPSession(ctx, phpSessID)
	if err != nil || sessData.UserID <= 0 {
		log.Printf("[chat-ai] session_verify failed: %v", err)
		writeJSON(w, http.StatusUnauthorized, map[string]any{
			"error": "Unauthorized",
		})
		return
	}
	userID := sessData.UserID

	if clientCSRF := strings.TrimSpace(r.Header.Get("X-CSRF-Token")); clientCSRF != "" {
		expectedCSRF := sessData.CSRFToken
		if expectedCSRF == "" {
			if c, cErr := r.Cookie("csrf_token"); cErr == nil {
				expectedCSRF = c.Value
			}
		}
		if expectedCSRF != "" && clientCSRF != expectedCSRF {
			writeJSON(w, http.StatusForbidden, map[string]any{
				"error": "Security validation failed",
			})
			return
		}
	}

	var reqBody ChatEnqueueRequest
	bodyBytes, err := io.ReadAll(io.LimitReader(r.Body, maxChatBodyBytes))
	if err != nil || len(bodyBytes) == 0 {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"error": "Missing message",
		})
		return
	}
	if err := json.Unmarshal(bodyBytes, &reqBody); err != nil {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"error": "Invalid JSON body",
		})
		return
	}
	message := strings.TrimSpace(reqBody.Message)
	if message == "" {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"error": "Message cannot be empty",
		})
		return
	}

	redisHost := os.Getenv("REDIS_AI_HOST")
	if redisHost == "" {
		redisHost = "trinity_redis_ai"
	}
	redisPort := os.Getenv("REDIS_AI_PORT")
	if redisPort == "" {
		redisPort = "6379"
	}

	if err := a.Redis.Ping(ctx).Err(); err != nil {
		log.Printf("[chat-ai] Redis ping error (%s:%s): %v", redisHost, redisPort, err)
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Service unavailable: " + err.Error(),
		})
		return
	}

	cooldownKey := fmt.Sprintf("%s%d", chatCooldownKeyPrefix, userID)
	acquired, err := a.Redis.SetNX(ctx, cooldownKey, "1", chatCooldownTTL).Result()
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Service unavailable: " + err.Error(),
		})
		return
	}
	if !acquired {
		writeJSON(w, http.StatusTooManyRequests, map[string]any{
			"error": "Too many requests. Please wait.",
		})
		return
	}

	taskID, err := generateHexTaskID()
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Service unavailable: failed to generate task_id",
		})
		return
	}

	now := time.Now()
	userTier := a.getChatUserTier(ctx, userID)
	score := CalcPriorityScore(userTier, now)

	payload := ChatTaskPayload{
		TaskID:    taskID,
		UserID:    userID,
		UserTier:  userTier,
		Message:   message,
		CreatedAt: now.Unix(),
	}
	payloadJSON, err := json.Marshal(payload)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Service unavailable: failed to marshal payload",
		})
		return
	}

	pendingKey := chatPendingKeyPrefix + taskID
	pipe := a.Redis.TxPipeline()
	pipe.Set(ctx, pendingKey, payloadJSON, chatPendingTTL)
	pipe.HSet(ctx, chatPendingHashKey, taskID, payloadJSON)
	pipe.ZAdd(ctx, chatPendingZSetKey, redis.Z{
		Score:  score,
		Member: taskID,
	})
	if _, err := pipe.Exec(ctx); err != nil {
		log.Printf("[chat-ai] Redis enqueue error for task=%s: %v", taskID, err)
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Service unavailable: " + err.Error(),
		})
		return
	}

	portNum, _ := strconv.Atoi(redisPort)
	writeJSON(w, http.StatusOK, map[string]any{
		"status":  "success",
		"task_id": taskID,
		"debug_connection": map[string]any{
			"host_detected": redisHost,
			"port_detected": portNum,
			"task_id":       taskID,
			"zset_key":      chatPendingZSetKey,
			"zset_score":    score,
			"user_tier":     userTier,
		},
	})
}

func (a *App) handleChatAIStream(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodGet {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{
			"error": "Method not allowed",
		})
		return
	}

	taskID := strings.TrimSpace(r.URL.Query().Get("task_id"))
	message := strings.TrimSpace(r.URL.Query().Get("message"))
	if taskID == "" || message == "" {
		writeJSON(w, http.StatusBadRequest, map[string]any{
			"error": "Missing task_id or message",
		})
		return
	}

	fastAPIURL := a.resolveFastAPIURL()
	if fastAPIURL == "" {
		writeJSON(w, http.StatusServiceUnavailable, map[string]any{
			"error": "FASTAPI_URL is not configured",
		})
		return
	}

	upstreamURL := fmt.Sprintf(
		"%s/stream?task_id=%s&message=%s",
		fastAPIURL,
		url.QueryEscape(taskID),
		url.QueryEscape(message),
	)

	req, err := http.NewRequestWithContext(r.Context(), http.MethodGet, upstreamURL, nil)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Failed to build upstream stream request",
		})
		return
	}
	req.Header.Set("Accept", "text/event-stream")

	streamClient := &http.Client{Timeout: 0}
	resp, err := streamClient.Do(req)
	if err != nil {
		if r.Context().Err() != nil {
			return
		}
		writeJSON(w, http.StatusBadGateway, map[string]any{
			"error": "Failed to connect AI stream service: " + err.Error(),
		})
		return
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 4096))
		writeJSON(w, resp.StatusCode, map[string]any{
			"error": fmt.Sprintf("AI stream returned %d: %s", resp.StatusCode, strings.TrimSpace(string(body))),
		})
		return
	}

	flusher, ok := w.(http.Flusher)
	if !ok {
		writeJSON(w, http.StatusInternalServerError, map[string]any{
			"error": "Streaming unsupported",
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
			if strings.TrimRight(string(line), "\r\n") == "" {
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