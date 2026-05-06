# Build from repository root: docker compose build upload-service
FROM golang:1.22-alpine AS build
WORKDIR /src
COPY upload-service/go.mod ./
COPY upload-service/main.go ./
RUN go mod tidy && CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /upload-service .

FROM alpine:3.20
RUN apk add --no-cache ca-certificates \
    && addgroup -g 1000 app \
    && adduser -D -u 1000 -G app app
COPY --from=build /upload-service /upload-service
USER 1000:1000
EXPOSE 8090
ENTRYPOINT ["/upload-service"]
