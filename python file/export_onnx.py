import os
import sys
import numpy as np
from sklearn.pipeline import Pipeline, FeatureUnion
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.linear_model import LogisticRegression
from sklearn.calibration import CalibratedClassifierCV
from sklearn.svm import LinearSVC
from sklearn.naive_bayes import ComplementNB
from sklearn.ensemble import VotingClassifier
from sklearn.model_selection import train_test_split
from sklearn.metrics import accuracy_score
from skl2onnx import convert_sklearn
from skl2onnx.common.data_types import StringTensorType

ML_DIR = os.path.dirname(os.path.abspath(__file__))
DATA_DIR = os.path.join(ML_DIR, "data")
MODEL_DIR = os.path.join(ML_DIR, "model")
ONNX_OUT = os.path.join(MODEL_DIR, "factscan_model.onnx")

sys.path.insert(0, ML_DIR)
from train import load_dataset  # noqa: F401
import onnxruntime as ort


def export_onnx():
    large_csv = os.path.join(DATA_DIR, "large_news_dataset.csv")
    sample_csv = os.path.join(DATA_DIR, "sample_dataset.csv")
    data_path = large_csv if os.path.exists(large_csv) else sample_csv

    X, y = load_dataset(data_path)
    X_train, X_test, y_train, y_test = train_test_split(
        X, y, test_size=0.2, random_state=42, stratify=y
    )

    # Pure word TF-IDF + Soft-Voting Ensemble supported natively by skl2onnx + ONNX Runtime Mobile
    tfidf = TfidfVectorizer(
        analyzer="word",
        ngram_range=(1, 3),
        max_features=20000,
        sublinear_tf=True,
        min_df=2,
        stop_words="english",
    )

    ensemble = VotingClassifier(
        estimators=[
            ("svc", CalibratedClassifierCV(LinearSVC(C=1.0, max_iter=3000, random_state=42), cv=3)),
            ("lr", LogisticRegression(C=3.0, max_iter=2500, class_weight="balanced", random_state=42)),
            ("cnb", ComplementNB(alpha=0.3, norm=True)),
        ],
        voting="soft",
        flatten_transform=False,
    )

    pipeline = Pipeline([
        ("tfidf", tfidf),
        ("clf", ensemble),
    ])

    pipeline.fit(X_train, y_train)
    acc = accuracy_score(y_test, pipeline.predict(X_test)) * 100.0
    print(f"[+] ONNX-compatible ensemble test accuracy: {acc:.2f}%")

    # Refit on full corpus before final export
    pipeline.fit(X, y)

    # Set target_opset=15 / ai.onnx.ml=3 for broad ONNX Runtime Mobile compatibility
    onnx_model = convert_sklearn(
        pipeline,
        initial_types=[("text_input", StringTensorType([None, 1]))],
        options={id(pipeline.named_steps["clf"]): {"zipmap": False}},
        target_opset={"": 15, "ai.onnx.ml": 3},
    )

    os.makedirs(MODEL_DIR, exist_ok=True)
    with open(ONNX_OUT, "wb") as f:
        f.write(onnx_model.SerializeToString())

    size_kb = os.path.getsize(ONNX_OUT) / 1024.0
    print(f"[+] Saved ONNX model: {ONNX_OUT} ({size_kb:.1f} KB)")

    # Verify with onnxruntime
    sess = ort.InferenceSession(ONNX_OUT, providers=["CPUExecutionProvider"])
    print("[*] ONNX Inputs:", [(i.name, i.type, i.shape) for i in sess.get_inputs()])
    print("[*] ONNX Outputs:", [(o.name, o.type, o.shape) for o in sess.get_outputs()])

    samples = np.array([
        ["World Health Organization launches new global TB diagnostics guidance"],
        ["Drinking boiled lemon water cures stage 4 cancer overnight!! SHARE BEFORE DELETED"],
    ])
    labels, probs = sess.run(None, {"text_input": samples})
    for text, label, prob in zip(samples[:, 0], labels, probs):
        verdict = "REAL" if int(label) == 1 else "FAKE"
        conf = float(prob[int(label)]) * 100.0
        print(f"    Test -> [{verdict} {conf:.1f}%] {text}")


if __name__ == "__main__":
    export_onnx()
