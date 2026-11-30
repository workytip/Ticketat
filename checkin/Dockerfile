# Build: a static binary (no C libraries), so the final image needs nothing else
FROM golang:1.27-alpine AS build
WORKDIR /src
COPY go.mod ./
RUN go mod download
COPY . .
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/checkin ./cmd/checkin

# Run: distroless has no shell or package manager (small, little to attack), and runs as non-root
FROM gcr.io/distroless/static-debian12:nonroot
COPY --from=build /out/checkin /checkin
EXPOSE 8090
HEALTHCHECK --interval=10s --timeout=3s --retries=3 CMD ["/checkin", "healthcheck"]
ENTRYPOINT ["/checkin"]
