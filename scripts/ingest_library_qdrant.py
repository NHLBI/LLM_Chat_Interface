#!/usr/bin/env python3
import argparse
import configparser
import hashlib
import json
import os
import sys
import time
import uuid
from typing import Dict, Any, List, Optional

import pymysql
import requests
import tiktoken
from qdrant_client import QdrantClient
from qdrant_client.http.models import PointStruct, Distance, VectorParams


DB = {
    "host": "127.0.0.1",
    "port": 3306,
    "user": None,
    "password": None,
    "db": "osi_chat_dev",
    "charset": "utf8mb4",
    "cursorclass": pymysql.cursors.DictCursor,
    "autocommit": True,
}

QDRANT_URL = "http://127.0.0.1:6333"
QDRANT_API_KEY = ""
QDRANT_COLLECTION = "nhlbi"

AZURE = {
    "key": "",
    "endpoint": "",
    "deployment": "text-embedding-3-small",
    "api_version": "2024-06-01",
}
OPENAI = {
    "key": "",
    "base": "https://api.openai.com/v1",
    "model": "text-embedding-3-small",
}

EMBED_DIM = 1536
DEFAULT_SOURCE_TAG = "library"
GLOBAL_USER = "__library_global__"
GLOBAL_CHAT = "__library_global__"


def _unquote(v: str) -> str:
    v = (v or "").strip()
    for token in (";", "#"):
        if token in v:
            v = v.split(token, 1)[0].rstrip()
    if len(v) >= 2 and v[0] in ("'", '"') and v[-1] == v[0]:
        v = v[1:-1]
    return v


def load_ini(path: str):
    global DB, QDRANT_URL, QDRANT_API_KEY, QDRANT_COLLECTION, AZURE, OPENAI, EMBED_DIM
    cfg = configparser.ConfigParser(interpolation=None)
    if not path or not cfg.read(path):
        raise RuntimeError(f"Config file not readable: {path}")

    if "database" in cfg:
        DB["host"] = _unquote(cfg["database"].get("host", DB["host"]))
        DB["db"] = _unquote(cfg["database"].get("dbname", DB["db"]))
        DB["user"] = _unquote(cfg["database"].get("username", DB["user"]))
        DB["password"] = _unquote(cfg["database"].get("password", DB["password"]))

    if "qdrant" in cfg:
        QDRANT_URL = _unquote(cfg["qdrant"].get("url", QDRANT_URL))
        QDRANT_API_KEY = _unquote(cfg["qdrant"].get("api_key", QDRANT_API_KEY))
        QDRANT_COLLECTION = _unquote(cfg["qdrant"].get("collection", QDRANT_COLLECTION))

    if "azure-embedding" in cfg:
        AZURE["key"] = _unquote(cfg["azure-embedding"].get("api_key", AZURE["key"]))
        AZURE["endpoint"] = _unquote(cfg["azure-embedding"].get("url", AZURE["endpoint"]))
        AZURE["deployment"] = _unquote(cfg["azure-embedding"].get("deployment_name", AZURE["deployment"]))
        AZURE["api_version"] = _unquote(cfg["azure-embedding"].get("api_version", AZURE["api_version"]))
        EMBED_DIM = 3072 if "large" in AZURE["deployment"] else 1536

    if "openai-embedding" in cfg:
        OPENAI["key"] = _unquote(cfg["openai-embedding"].get("api_key", OPENAI["key"]))
        OPENAI["base"] = _unquote(cfg["openai-embedding"].get("base", OPENAI["base"]))
        OPENAI["model"] = _unquote(cfg["openai-embedding"].get("model", OPENAI["model"]))
        EMBED_DIM = 3072 if "large" in OPENAI["model"] else 1536


def db_conn():
    return pymysql.connect(**DB)


def token_encoder():
    try:
        return tiktoken.get_encoding("cl100k_base")
    except Exception:
        return tiktoken.encoding_for_model("gpt-4o-mini")


def token_len(text: str) -> int:
    return len(token_encoder().encode(text))


def chunk_text(text: str, max_tokens=8000, overlap=50) -> List[str]:
    enc = token_encoder()
    toks = enc.encode(text or "")
    chunks = []
    start = 0
    while start < len(toks):
        end = min(start + max_tokens, len(toks))
        chunks.append(enc.decode(toks[start:end]))
        if end == len(toks):
            break
        start = max(0, end - overlap)
    return chunks


def _post_json_with_retry(url: str, headers: Dict[str, str], payload: Dict[str, Any], timeout: int = 90):
    backoff = 1.0
    for attempt in range(8):
        try:
            r = requests.post(url, headers=headers, json=payload, timeout=timeout)
            if r.status_code in (429, 500, 502, 503, 504):
                raise requests.HTTPError(f"{r.status_code} {r.text[:200]}")
            r.raise_for_status()
            return r
        except Exception:
            if attempt >= 7:
                raise
            time.sleep(backoff)
            backoff = min(backoff * 2.0, 30.0)


def embed_batch(batch: List[str]) -> List[List[float]]:
    if AZURE["key"] and AZURE["endpoint"]:
        url = f"{AZURE['endpoint'].rstrip('/')}/openai/deployments/{AZURE['deployment']}/embeddings?api-version={AZURE['api_version']}"
        headers = {"api-key": AZURE["key"], "Content-Type": "application/json"}
        r = _post_json_with_retry(url, headers, {"input": batch})
        data = r.json()["data"]
        vectors = [None] * len(batch)
        for item in data:
            vectors[item["index"]] = item["embedding"]
        return vectors
    if OPENAI["key"]:
        url = f"{OPENAI['base'].rstrip('/')}/embeddings"
        headers = {"Authorization": f"Bearer {OPENAI['key']}", "Content-Type": "application/json"}
        r = _post_json_with_retry(url, headers, {"model": OPENAI["model"], "input": batch})
        data = r.json()["data"]
        vectors = [None] * len(batch)
        for item in data:
            vectors[item["index"]] = item["embedding"]
        return vectors
    raise RuntimeError("No embedding backend configured")


def qdrant_client():
    return QdrantClient(url=QDRANT_URL, api_key=QDRANT_API_KEY, timeout=600.0)


def ensure_collection(client: QdrantClient, collection: str, dim: int):
    try:
        client.create_collection(
            collection_name=collection,
            vectors_config=VectorParams(size=dim, distance=Distance.COSINE),
        )
    except Exception:
        info = client.get_collection(collection)
        vc = getattr(info.config, "vectors", None) or getattr(info.config, "vectors_config", None)
        size = getattr(vc, "size", None) if vc is not None else None
        if isinstance(vc, dict):
            size = vc.get("size")
        if size and int(size) != int(dim):
            raise RuntimeError(f"Collection '{collection}' vector size is {size}, expected {dim}")


def point_id(library_id: int, model: str, content_sha: str, chunk_index: int) -> str:
    key = f"library|{library_id}|{model}|{content_sha}|{chunk_index}"
    return str(uuid.uuid5(uuid.NAMESPACE_URL, key))


def ensure_rag_library_index_table():
    ddl = """
    CREATE TABLE IF NOT EXISTS rag_library_index (
      id BIGINT NOT NULL AUTO_INCREMENT,
      library_id INT NOT NULL,
      content_sha256 CHAR(64) DEFAULT NULL,
      embedding_model VARCHAR(64) NOT NULL,
      vector_backend VARCHAR(32) NOT NULL DEFAULT 'qdrant',
      collection VARCHAR(64) NOT NULL DEFAULT 'nhlbi',
      chunk_count INT NOT NULL DEFAULT 0,
      ready TINYINT(1) NOT NULL DEFAULT 0,
      created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (id),
      UNIQUE KEY uniq_library_model_sha (library_id, embedding_model, content_sha256),
      KEY idx_rag_library_ready (ready),
      CONSTRAINT fk_rag_library_library FOREIGN KEY (library_id) REFERENCES library(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    """
    with db_conn() as conn, conn.cursor() as cur:
        cur.execute(ddl)


def fetch_libraries(library_id: Optional[int] = None) -> List[Dict[str, Any]]:
    where = "WHERE deleted = 0"
    params = []
    if library_id is not None:
        where += " AND id = %s"
        params.append(library_id)
    sql = f"SELECT id, name, content, source, prompt FROM library {where} ORDER BY id ASC"
    with db_conn() as conn, conn.cursor() as cur:
        cur.execute(sql, params)
        return cur.fetchall()


def update_library_tokens(library_id: int, tokens: int):
    with db_conn() as conn, conn.cursor() as cur:
        cur.execute("UPDATE library SET library_token_length=%s WHERE id=%s", (tokens, library_id))


def upsert_rag_library_index(library_id: int, content_sha: str, model: str, collection: str, chunk_count: int, ready: int):
    with db_conn() as conn, conn.cursor() as cur:
        cur.execute(
            """
            INSERT INTO rag_library_index (library_id, content_sha256, embedding_model, vector_backend, collection, chunk_count, ready)
            VALUES (%s, %s, %s, 'qdrant', %s, %s, %s)
            ON DUPLICATE KEY UPDATE chunk_count=VALUES(chunk_count), ready=VALUES(ready), updated_at=CURRENT_TIMESTAMP
            """,
            (library_id, content_sha, model, collection, chunk_count, ready),
        )


def ingest_library_row(row: Dict[str, Any], chunk_tokens: int, chunk_overlap: int, batch_size: int) -> Dict[str, Any]:
    library_id = int(row["id"])
    name = row.get("name") or f"library-{library_id}"
    content = row.get("content") or ""
    source = row.get("source") or DEFAULT_SOURCE_TAG
    prompt = row.get("prompt") or ""
    content_sha = hashlib.sha256(content.encode("utf-8", errors="ignore")).hexdigest()
    model_name = AZURE["deployment"] if (AZURE["key"] and AZURE["endpoint"]) else OPENAI["model"]

    tokens = token_len(content)
    update_library_tokens(library_id, tokens)

    chunks = chunk_text(content, max_tokens=chunk_tokens, overlap=chunk_overlap) if content else []
    if not chunks:
        upsert_rag_library_index(library_id, content_sha, model_name, QDRANT_COLLECTION, 0, 0)
        return {"library_id": library_id, "name": name, "chunks": 0, "tokens": tokens, "ready": False}

    client = qdrant_client()
    ensure_collection(client, QDRANT_COLLECTION, EMBED_DIM)

    total = 0
    payloads: List[Dict[str, Any]] = []
    vectors_in: List[str] = []
    points: List[PointStruct] = []

    for idx, ch in enumerate(chunks):
        payload = {
            "user_id": GLOBAL_USER,
            "chat_id": GLOBAL_CHAT,
            "library_id": library_id,
            "document_id": None,
            "version": 1,
            "filename": name,
            "source": source,
            "library_prompt": prompt,
            "deleted": False,
            "content_sha256": content_sha,
            "embedding_model": model_name,
            "chunk_index": idx,
            "chunk_text": ch,
        }
        payloads.append(payload)
        vectors_in.append(ch)

        if len(vectors_in) >= batch_size:
            vecs = embed_batch(vectors_in)
            for v, p in zip(vecs, payloads):
                points.append(PointStruct(id=point_id(library_id, model_name, content_sha, p["chunk_index"]), vector=v, payload=p))
            client.upsert(collection_name=QDRANT_COLLECTION, points=points, wait=True)
            total += len(points)
            vectors_in = []
            payloads = []
            points = []

    if vectors_in:
        vecs = embed_batch(vectors_in)
        for v, p in zip(vecs, payloads):
            points.append(PointStruct(id=point_id(library_id, model_name, content_sha, p["chunk_index"]), vector=v, payload=p))
        client.upsert(collection_name=QDRANT_COLLECTION, points=points, wait=True)
        total += len(points)

    upsert_rag_library_index(library_id, content_sha, model_name, QDRANT_COLLECTION, total, 1)
    return {"library_id": library_id, "name": name, "chunks": total, "tokens": tokens, "ready": True}


def main():
    parser = argparse.ArgumentParser(description="Ingest library rows into Qdrant.")
    parser.add_argument("--config", default=os.environ.get("CHAT_CONFIG_PATH", "/etc/apps/chatdev_config.ini"))
    parser.add_argument("--library-id", type=int, default=None, help="Single library id to ingest")
    parser.add_argument("--chunk-tokens", type=int, default=8000)
    parser.add_argument("--chunk-overlap", type=int, default=50)
    parser.add_argument("--batch-size", type=int, default=64)
    parser.add_argument("--json", action="store_true")
    args = parser.parse_args()

    load_ini(args.config)
    ensure_rag_library_index_table()

    rows = fetch_libraries(args.library_id)
    if not rows:
        output = {"ok": True, "message": "No libraries to ingest", "results": []}
        print(json.dumps(output) if args.json else "No libraries to ingest.")
        return

    results = []
    ok = True
    for row in rows:
        try:
            results.append(ingest_library_row(row, args.chunk_tokens, args.chunk_overlap, args.batch_size))
        except Exception as exc:
            ok = False
            results.append({
                "library_id": int(row.get("id", 0)),
                "name": row.get("name", ""),
                "error": str(exc),
            })

    output = {"ok": ok, "config": args.config, "collection": QDRANT_COLLECTION, "results": results}
    if args.json:
        print(json.dumps(output, ensure_ascii=False))
    else:
        print(json.dumps(output, ensure_ascii=False, indent=2))

    if not ok:
        sys.exit(1)


if __name__ == "__main__":
    main()
