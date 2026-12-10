FROM golang:1.26-alpine AS builder
WORKDIR /app

COPY . .
RUN go mod init generative-proxy && \
    go get github.com/redis/go-redis/v9@v9.7.3 github.com/joho/godotenv@v1.5.1 github.com/go-sql-driver/mysql@v1.8.1 && \
    CGO_ENABLED=0 GOOS=linux go build -trimpath -ldflags="-s -w" -o /app/go-proxy .

FROM alpine:3.20
RUN apk add --no-cache ca-certificates
WORKDIR /app

COPY --from=builder /app/go-proxy /app/go-proxy
EXPOSE 8080
CMD ["/app/go-proxy"]