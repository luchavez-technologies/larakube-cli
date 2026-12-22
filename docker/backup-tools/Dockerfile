# Tools the backup needs that app images don't ship: sqlite3 for SQLite's online
# backup, and GNU tar for --transform when adding the snapshots to a volume archive.
FROM alpine:3.25.1

RUN apk add --no-cache 'sqlite~3.54' tar gzip

USER 0
ENTRYPOINT []
CMD ["sleep", "3600"]
