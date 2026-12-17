import json
import os
import sys
import time

# 防止 Windows 控制台编码导致 print 中文报错
for _stream in (sys.stdout, sys.stderr):
    try:
        _stream.reconfigure(encoding="utf-8", errors="replace")
    except Exception:
        pass

from flask import Flask, Response, request, jsonify
from flask_cors import CORS
from openai import OpenAI
from dotenv import load_dotenv
from pypdf import PdfReader

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
# 明确从脚本所在目录读取 .env，避免从其它目录启动时找不到
load_dotenv(os.path.join(BASE_DIR, ".env"))

app = Flask(__name__)
CORS(app)

API_KEY = (os.getenv("DEEPSEEK_API_KEY") or "").strip()
if not API_KEY:
    print("[警告] 未读取到 DEEPSEEK_API_KEY，请检查 backend-python/.env", flush=True)

client = OpenAI(
    api_key=API_KEY or "missing-key",
    base_url="https://api.deepseek.com",
)

# session_id -> 文档全文 / 文件名，按会话隔离
session_docs = {}
session_doc_names = {}


def uploads_dir():
    return os.path.abspath(os.path.join(BASE_DIR, "..", "backend-php", "uploads"))


def clean_history(history):
    if not isinstance(history, list):
        return []

    cleaned = []
    for item in history[-12:]:
        if not isinstance(item, dict):
            continue

        role = item.get("role")
        if role == "ai":
            role = "assistant"

        content = item.get("content")
        content = content.strip() if isinstance(content, str) else ""

        if role not in ("user", "assistant") or not content:
            continue

        if cleaned and cleaned[-1]["role"] == role:
            # 连续同角色消息合并，保留全部内容
            cleaned[-1]["content"] += "\n\n" + content
        else:
            cleaned.append({"role": role, "content": content})

    # 当前这一轮的用户消息会单独追加，避免与 history 里的最后一条重复
    while cleaned and cleaned[-1]["role"] == "user":
        cleaned.pop()

    return cleaned


def sse(obj):
    # 纯 ASCII 的 str：不受 WSGI latin-1 与 Windows 终端编码影响
    return "data: " + json.dumps(obj, ensure_ascii=True) + "\n\n"


def sse_response(generator):
    resp = Response(generator, mimetype="text/event-stream")
    # 不使用 Connection: keep-alive（hop-by-hop 头由 WSGI 服务器管理）
    resp.headers["Cache-Control"] = "no-cache, no-store, no-transform"
    resp.headers["X-Accel-Buffering"] = "no"
    return resp


@app.route("/api/health", methods=["GET"])
def health():
    return jsonify({
        "status": "ok",
        "api_key_loaded": bool(API_KEY),
        "sessions_with_doc": len(session_docs),
    })


@app.route("/api/sse_test", methods=["GET"])
def sse_test():
    """最小化 SSE 自检：完整收到 3 条数据 + done 即说明流式链路正常。"""
    def generate():
        for i in range(1, 4):
            time.sleep(0.3)
            yield sse({"text": f"第{i}条测试消息\n", "done": False})
        yield sse({"text": "", "done": True})

    return sse_response(generate())


@app.route("/api/load_doc", methods=["POST"])
def load_doc():
    data = request.get_json(silent=True) or {}
    filename = data.get("filename")
    session_id = str(data.get("session_id") or "default")

    if not filename:
        return jsonify({"status": "error", "message": "缺少文件名"})

    filename = os.path.basename(str(filename))
    filepath = os.path.join(uploads_dir(), filename)

    if not os.path.isfile(filepath):
        return jsonify({"status": "error", "message": f"文件不存在: {filename}"})

    try:
        lower = filename.lower()
        if lower.endswith(".txt"):
            with open(filepath, "rb") as f:
                raw = f.read()

            text = None
            # 优先 UTF-8（含 BOM），其次 GB18030，兼容中文 Windows 记事本
            for encoding in ("utf-8-sig", "gb18030"):
                try:
                    text = raw.decode(encoding)
                    break
                except UnicodeDecodeError:
                    continue
            if text is None:
                text = raw.decode("utf-8", errors="ignore")
        elif lower.endswith(".pdf"):
            reader = PdfReader(filepath)
            text = "".join((page.extract_text() or "") for page in reader.pages)
        else:
            return jsonify({"status": "error", "message": "仅支持 txt/pdf"})

        session_docs[session_id] = text
        session_doc_names[session_id] = filename
        print(f"[load_doc] session={session_id} file={filename} chars={len(text)}", flush=True)

        return jsonify({
            "status": "success",
            "length": len(text),
            "filename": filename,
        })
    except Exception as e:
        print("[load_doc] 解析文档报错:", repr(e), flush=True)
        return jsonify({"status": "error", "message": str(e)})


@app.route("/api/clear_doc", methods=["POST"])
def clear_doc():
    data = request.get_json(silent=True) or {}
    session_id = data.get("session_id")
    filename = data.get("filename")

    if filename:
        # 文档可能同时被多个会话绑定：按文件名清理所有绑定它的会话
        filename = os.path.basename(str(filename))
        targets = [sid for sid, name in session_doc_names.items() if name == filename]
        for sid in targets:
            session_docs.pop(sid, None)
            session_doc_names.pop(sid, None)
        print(f"[clear_doc] file={filename} cleared_sessions={targets}", flush=True)
    elif session_id is not None:
        session_id = str(session_id)
        session_docs.pop(session_id, None)
        session_doc_names.pop(session_id, None)

    return jsonify({"status": "success"})


@app.route("/api/delete_session", methods=["POST"])
def delete_session():
    data = request.get_json(silent=True) or {}
    session_id = data.get("session_id")
    if session_id:
        session_id = str(session_id)
        session_docs.pop(session_id, None)
        session_doc_names.pop(session_id, None)
    return jsonify({"status": "success"})


@app.route("/api/chat", methods=["POST"])
def chat():
    data = request.get_json(silent=True) or {}
    user_message = str(data.get("message") or "").strip()
    session_id = str(data.get("session_id") or "default")
    history = data.get("history", [])

    if not user_message:
        return jsonify({"error": "消息不能为空"}), 400

    doc_text = session_docs.get(session_id, "")
    sys_prompt = "你是一个乐于助人的企业级 AI 知识库助手，请使用中文回答。"

    if doc_text:
        sys_prompt += (
            "\n\n【当前会话参考文档】：\n"
            "请优先基于以下文档内容回答；若文档中没有相关信息，请明确说明。\n\n"
            + doc_text[:12000]
        )

    messages = [{"role": "system", "content": sys_prompt}]
    messages.extend(clean_history(history))
    messages.append({"role": "user", "content": user_message})

    def generate():
        got_any = False
        stream = None
        try:
            # 先发一个 SSE 注释帧，让浏览器尽早收到响应头
            yield ": connected\n\n"

            print("=== 开始请求 DeepSeek ===", flush=True)
            print("session:", session_id, flush=True)
            print("message:", user_message, flush=True)

            stream = client.chat.completions.create(
                model="deepseek-chat",
                messages=messages,
                stream=True,
                temperature=0.3,
                frequency_penalty=0.5,
                timeout=60,
                max_tokens=1024,
            )

            for chunk in stream:
                choices = getattr(chunk, "choices", None) or []
                if not choices:
                    continue

                delta = getattr(choices[0], "delta", None)
                if not delta:
                    continue

                text = getattr(delta, "content", None)
                if not text:
                    text = getattr(delta, "reasoning_content", None)

                if text:
                    got_any = True
                    yield sse({"text": text, "done": False})

            print(f"=== DeepSeek 流结束 got_any={got_any} ===", flush=True)

            if not got_any:
                yield sse({"text": "（模型没有返回内容，请查看 Python 终端日志）", "done": False})

            yield sse({"text": "", "done": True})

        except GeneratorExit:
            # 浏览器刷新/关闭页面，或前端调用了 AbortController.abort()
            print("=== 客户端已断开，停止生成 ===", flush=True)
            raise
        except Exception as e:
            print("=== 调用大模型报错 ===", repr(e), flush=True)
            # 用独立的 error 字段，前端可保留已收到的部分内容
            yield sse({"error": f"调用大模型失败：{e}", "done": True})
        finally:
            # 及时关闭上游流，释放 DeepSeek 连接
            if stream is not None:
                try:
                    stream.close()
                except Exception:
                    pass
            print(f"=== generate() 结束 got_any={got_any} ===", flush=True)

    return sse_response(generate())


if __name__ == "__main__":
    print("=== AI 后端已启动 (纯 ASCII SSE 版) ===", flush=True)
    print("=== 自检: GET http://127.0.0.1:5000/api/sse_test ===", flush=True)
    app.run(host="127.0.0.1", port=5000, debug=False, threaded=True, use_reloader=False)
